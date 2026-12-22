<?php

use App\Models\UpdateHistory;
use App\Support\Runtime\DependencyRuntime;
use Illuminate\Database\Migrations\Migration;

/*
 * Fail closed before the first 1.0.129 schema migration (2026_11_30).
 * The installed 1.0.128 MySQL updater restores rows from its backup but cannot
 * remove tables created by failed migrations. Authenticating the entire staged
 * dependency runtime here prevents an unsigned/tampered update from changing
 * schema at all. Full activation and fresh-process probes remain mandatory in
 * the later dependency-runtime migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Fresh Setup ZIP uses its own vendor/; no staged update is present.
        if (! is_dir(base_path('deps-1.0.129'))) {
            return;
        }

        $run = UpdateHistory::query()
            ->where('status', 'running')
            ->where('to_version', '1.0.129')
            ->latest('id')
            ->first();

        $authorization = $run === null ? null : [
            'status' => (string) $run->status,
            'to_version' => (string) $run->to_version,
            'package_hash' => strtolower((string) $run->package_hash),
        ];

        // Pure verification: release signer, OIDC issuer, DSSE, trusted root,
        // artifact hash, PHP platform and every staged dependency file. No
        // pointer is activated and no database table is modified.
        DependencyRuntime::forApplication()->verify('deps-1.0.129', $authorization);
    }

    public function down(): void
    {
        // No persistent state is written by the preflight.
    }
};