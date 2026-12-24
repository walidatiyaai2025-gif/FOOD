<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->addIndexIfMissing('arkan_preview_rows', ['environment', 'source_table', 'operational_parent_id'], 'arkan_preview_env_table_parent_idx');
        $this->addIndexIfMissing('arkan_operational_jobs', ['status', 'domain', 'id'], 'arkan_ops_jobs_status_domain_idx');
        $this->addIndexIfMissing('orders', ['store_id', 'channel', 'status', 'created_at'], 'orders_store_channel_status_created_idx');
        $this->addIndexIfMissing('invoices', ['b2b_customer_id', 'status', 'issued_at'], 'invoices_b2b_status_issued_idx');
    }

    public function down(): void
    {
        $this->dropIndexIfExists('arkan_preview_rows', 'arkan_preview_env_table_parent_idx');
        $this->dropIndexIfExists('arkan_operational_jobs', 'arkan_ops_jobs_status_domain_idx');
        $this->dropIndexIfExists('orders', 'orders_store_channel_status_created_idx');
        $this->dropIndexIfExists('invoices', 'invoices_b2b_status_issued_idx');
    }

    /** @param list<string> $columns */
    private function addIndexIfMissing(string $table, array $columns, string $indexName): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        foreach ($columns as $col) {
            if (! Schema::hasColumn($table, $col)) {
                return;
            }
        }
        if ($this->indexExists($table, $indexName)) {
            return;
        }
        Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName): void {
            $blueprint->index($columns, $indexName);
        });
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (! Schema::hasTable($table) || ! $this->indexExists($table, $indexName)) {
            return;
        }
        Schema::table($table, function (Blueprint $blueprint) use ($indexName): void {
            $blueprint->dropIndex($indexName);
        });
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? '') === $indexName) {
                    return true;
                }
            }

            return false;
        }

        $rows = DB::select('SHOW INDEX FROM `'.$table.'` WHERE Key_name = ?', [$indexName]);

        return $rows !== [];
    }
};
