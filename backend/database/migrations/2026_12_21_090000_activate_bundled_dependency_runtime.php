<?php

use App\Models\UpdateHistory;
use App\Support\Runtime\DependencyRuntime;
use App\Support\Runtime\SigstoreBundleVerifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/*
 * Runs inside the installed 1.0.128 UpdateManager migrate stage. Any failure is
 * rethrown so the updater performs its complete file + database rollback; the
 * activation pointer is removed first so no partially activated state remains.
 */
return new class extends Migration
{
    public function up(): void
    {
        $directory = 'deps-1.0.129';
        $dir = base_path($directory);
        $statusFile = storage_path('app/system/dependency-runtime-status.json');
        @mkdir(dirname($statusFile), 0775, true);

        $provenance = static function (string $lockPath) use ($dir): array {
            $root = (string) @file_get_contents($dir.'/sigstore-trusted-root.jsonl');
            $bundle = (string) @file_get_contents($dir.'/runtime.lock.sigstore.json');
            if ($root === '' || $bundle === '') {
                throw new RuntimeException('Runtime provenance bundle or Sigstore trusted root is missing.');
            }

            return SigstoreBundleVerifier::fromTrustedRootJsonl($root)->verify($bundle, (string) hash_file('sha256', $lockPath));
        };

        $run = UpdateHistory::query()->where('status', 'running')->latest('id')->first();
        $authorization = $run === null ? null : [
            'status' => (string) $run->status,
            'to_version' => (string) $run->to_version,
            'package_hash' => strtolower((string) $run->package_hash),
        ];

        $runtime = new DependencyRuntime(base_path(), $provenance);
        try {
            $lock = $runtime->activate($directory, $authorization);
        } catch (Throwable $e) {
            $runtime->recover(null);
            file_put_contents($statusFile, json_encode(['version' => '1.0.129', 'state' => 'failed', 'reason' => $e->getMessage(), 'at' => gmdate('c')], JSON_PRETTY_PRINT));
            Log::error('FOODEX dependency runtime activation failed; update will roll back', ['reason' => $e->getMessage()]);

            throw new RuntimeException('Dependency runtime activation failed: '.$e->getMessage(), 0, $e);
        }
        file_put_contents($statusFile, json_encode([
            'version' => '1.0.129', 'state' => 'active', 'at' => gmdate('c'),
            'lock_sha256' => $lock['lock_sha256'], 'package_sha256' => $lock['package_hash'],
            'signer' => $lock['provenance']['identity'] ?? null,
        ], JSON_PRETTY_PRINT));
    }

    public function down(): void
    {
        @unlink(storage_path('app/system/dependency-runtime.json'));
        file_put_contents(storage_path('app/system/dependency-runtime-status.json'), json_encode(['version' => '1.0.129', 'state' => 'rolled-back', 'at' => gmdate('c')]));
    }
};
