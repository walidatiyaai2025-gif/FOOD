<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Production shadow reads support both direct SQL Server and verified HTTPS Connector API
 * after Super Admin activation. Native materialization remains gated by certification.
 */
final class ArkanOperationalAccess
{
    public function canRead(): bool
    {
        if (app()->environment('local')) {
            return Schema::hasTable('arkan_convergence_state') && (app(ArkanConvergence::class)->state('operational.control')['enabled'] ?? false);
        }

        if (! app(ArkanGateService::class)->allowsOperationalReads()
            || ! Schema::hasTable('arkan_convergence_state')) {
            return false;
        }

        if ((app(ArkanConvergence::class)->state('operational.control')['paused'] ?? false) === true) {
            return false;
        }

        $settings = app(ArkanIntegrationSettings::class)->snapshot();
        if (! $settings['enabled'] || $settings['environment'] !== 'production') {
            return false;
        }

        $conn = $settings['connection'];
        if (($conn['mode'] ?? '') === 'connector_api') {
            return trim((string) ($conn['endpoint'] ?? '')) !== ''
                && (bool) ($conn['token_configured'] ?? false);
        }

        return ($conn['mode'] ?? '') === 'direct_sql'
            && trim((string) ($conn['host'] ?? '')) !== ''
            && trim((string) ($conn['username'] ?? '')) !== ''
            && (bool) ($conn['password_configured'] ?? false)
            && strcasecmp((string) ($conn['database'] ?? ''), 'Foodex') === 0;
    }

    public function assertRead(): void
    {
        if (! $this->canRead()) {
            throw new RuntimeException('Arkan operational reads are disabled.');
        }
    }

    public function canMaterialize(): bool
    {
        $allowedDriver = app()->runningUnitTests()
            || in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

        return $allowedDriver
            && (app()->environment('local') || (app(ArkanGateService::class)->allowsNativeMaterialization() && $this->canRead()));
    }

    public function assertMaterialization(): void
    {
        if (! $this->canMaterialize()) {
            throw new RuntimeException('Arkan operational materialization awaits certified production acceptance.');
        }
    }
}
