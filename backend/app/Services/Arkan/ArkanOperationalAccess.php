<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Production shadow reads are a separate opt-in, not an implicit consequence of
 * saving credentials. Native materialization stays a separate certification gate.
 */
final class ArkanOperationalAccess
{
    public function canRead(): bool
    {
        if (app()->environment('local')) {
            return Schema::hasTable('arkan_convergence_state') && (app(ArkanConvergence::class)->state('operational.control')['enabled'] ?? false);
        }

        if (! config('arkan.allow_operational_reads', false)
            || ! Schema::hasTable('arkan_convergence_state')) {
            return false;
        }

        if ((app(ArkanConvergence::class)->state('operational.control')['paused'] ?? false) === true) {
            return false;
        }

        $settings = app(ArkanIntegrationSettings::class)->snapshot();

        return $settings['enabled']
            && $settings['environment'] === 'production'
            && $settings['connection']['mode'] === 'direct_sql'
            && $settings['connection']['host'] !== ''
            && $settings['connection']['username'] !== ''
            && $settings['connection']['password_configured']
            && strcasecmp($settings['connection']['database'], 'Foodex') === 0;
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
            && (app()->environment('local') || (config('arkan.allow_native_materialization', false) && $this->canRead()));
    }

    public function assertMaterialization(): void
    {
        if (! $this->canMaterialize()) {
            throw new RuntimeException('Arkan operational materialization awaits certified production acceptance.');
        }
    }
}
