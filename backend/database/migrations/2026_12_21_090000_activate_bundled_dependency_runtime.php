<?php

use App\Support\Runtime\DependencyRuntime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/*
 * Runs inside the installed updater's migrate step (and its rollback envelope).
 * Fail-safe: if the signed runtime cannot be verified or probed, the legacy
 * vendor/ runtime stays active and the update is NOT failed, so business data
 * and the 1.0.128-compatible runtime remain intact. Status is recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        $status = ['version' => '1.0.129', 'at' => gmdate('c')];
        try {
            if (! config('foodex_runtime_trust.allow_activation', true)) {
                throw new RuntimeException('Activation disabled by FOODEX_ALLOW_RUNTIME_ACTIVATION.');
            }
            $runtime = new DependencyRuntime(base_path(), (string) config('foodex_runtime_trust.public_key', ''));
            $lock = $runtime->activate('deps-1.0.129');
            $status += ['state' => 'active', 'lock_sha256' => $lock['lock_sha256']];
        } catch (Throwable $e) {
            $status += ['state' => 'legacy-vendor', 'reason' => $e->getMessage()];
            Log::warning('FOODEX dependency runtime not activated', $status);
        }
        @mkdir(storage_path('app/system'), 0775, true);
        file_put_contents(storage_path('app/system/dependency-runtime-status.json'), json_encode($status, JSON_PRETTY_PRINT));
    }

    public function down(): void
    {
        @unlink(storage_path('app/system/dependency-runtime.json'));
    }
};
