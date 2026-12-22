<?php

use App\Models\UpdateHistory;
use App\Support\Runtime\DependencyRuntime;
use App\Support\Runtime\DependencyRuntimeLifecycle;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/*
 * Establishes the 1.0.129 dependency runtime for every lifecycle
 * (see DependencyRuntimeLifecycle). On a Dashboard upgrade any failure is
 * rethrown so the installed updater rolls back files and database; the
 * activation pointer is removed first so no partial state remains.
 */
return new class extends Migration
{
    public function up(): void
    {
        $system = storage_path('app/system');
        @mkdir($system, 0775, true);

        $run = UpdateHistory::query()->where('status', 'running')->latest('id')->first();
        $authorization = $run === null ? null : [
            'status' => (string) $run->status,
            'to_version' => (string) $run->to_version,
            'package_hash' => strtolower((string) $run->package_hash),
        ];

        $runtime = DependencyRuntime::forApplication();
        $hadPointer = is_file($runtime->pointerPath());
        try {
            $result = (new DependencyRuntimeLifecycle($runtime, base_path()))->apply('1.0.129', $authorization);
        } catch (Throwable $e) {
            if (! $hadPointer) {
                $runtime->recover(null);
            }
            file_put_contents($system.'/dependency-runtime-status.json', (string) json_encode(
                ['version' => '1.0.129', 'state' => 'failed', 'reason' => $e->getMessage(), 'at' => gmdate('c')], JSON_PRETTY_PRINT));
            Log::error('FOODEX dependency runtime could not be established', ['reason' => $e->getMessage()]);

            throw new RuntimeException('Dependency runtime activation failed: '.$e->getMessage(), 0, $e);
        }

        if ($result['state'] === 'vendor-native') {
            // Fresh install / clean checkout: vendor/ verified against composer.lock. Clear any
            // stale record of this version so the selector does not refuse a valid vendor/.
            @unlink($system.'/dependency-runtime-status.json');
            file_put_contents($system.'/dependency-runtime-vendor.json', (string) json_encode(
                $result + ['version' => '1.0.129', 'at' => gmdate('c')], JSON_PRETTY_PRINT));

            return;
        }

        file_put_contents($system.'/dependency-runtime-status.json', (string) json_encode(
            $result + ['version' => '1.0.129', 'at' => gmdate('c')], JSON_PRETTY_PRINT));
    }

    public function down(): void
    {
        @unlink(storage_path('app/system/dependency-runtime.json'));
        @unlink(storage_path('app/system/dependency-runtime-vendor.json'));
        file_put_contents(storage_path('app/system/dependency-runtime-status.json'), (string) json_encode(['version' => '1.0.129', 'state' => 'rolled-back', 'at' => gmdate('c')]));
    }
};
