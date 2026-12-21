<?php

use App\Models\UpdateHistory;
use App\Support\Runtime\DependencyRuntime;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/*
 * Runs inside the installed 1.0.128 UpdateManager migrate stage, after its
 * UpdatePackageValidator has hash-verified the uploaded ZIP. Authorization is
 * the in-progress UpdateHistory row created by that authorized Dashboard run.
 * Fail-safe: refusal keeps legacy vendor/ active and does not fail the update.
 */
return new class extends Migration
{
    public function up(): void
    {
        $status = ['version' => '1.0.129', 'at' => gmdate('c')];
        try {
            $run = UpdateHistory::query()->where('status', 'running')->latest('id')->first();
            $authorization = $run === null ? null : [
                'status' => (string) $run->status,
                'to_version' => (string) $run->to_version,
                'package_hash' => strtolower((string) $run->package_hash),
            ];
            $lock = (new DependencyRuntime(base_path()))->activate('deps-1.0.129', $authorization);
            $status += ['state' => 'active', 'lock_sha256' => $lock['lock_sha256'], 'package_sha256' => $lock['package_hash']];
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
