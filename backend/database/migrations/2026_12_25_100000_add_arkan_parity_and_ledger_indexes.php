<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('arkan_preview_rows')) {
            Schema::table('arkan_preview_rows', function (Blueprint $table): void {
                if (! Schema::hasColumn('arkan_preview_rows', 'source_customer_id')) {
                    $table->unsignedBigInteger('source_customer_id')->nullable()->after('source_id');
                    $table->index(['environment', 'source_table', 'source_customer_id', 'source_id'], 'arkan_preview_customer_idx');
                }
                if (! Schema::hasColumn('arkan_preview_rows', 'source_header_id')) {
                    $table->unsignedBigInteger('source_header_id')->nullable()->after('source_customer_id');
                    $table->index(['environment', 'source_table', 'source_header_id', 'source_id'], 'arkan_preview_header_idx');
                }
            });
        }

        if (Schema::hasTable('product_selling_units') && ! Schema::hasColumn('product_selling_units', 'source_cost')) {
            Schema::table('product_selling_units', function (Blueprint $table): void {
                $table->decimal('source_cost', 14, 3)->nullable()->after('price');
            });
        }

        if (! Schema::hasTable('arkan_reconciliation_runs')) {
            Schema::create('arkan_reconciliation_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('environment', 20)->default('production');
                $table->string('app_version', 32);
                $table->string('mapping_version', 32)->default('1.0.138');
                $table->string('status', 24)->default('queued');
                $table->string('scope', 64)->default('full');
                $table->unsignedInteger('matched_count')->default(0);
                $table->unsignedInteger('mismatched_count')->default(0);
                $table->unsignedInteger('missing_count')->default(0);
                $table->unsignedInteger('extra_count')->default(0);
                $table->unsignedInteger('duplicate_count')->default(0);
                $table->unsignedInteger('blocked_reports_count')->default(0);
                $table->decimal('report_coverage_pct', 6, 2)->default(0);
                $table->decimal('match_rate_pct', 6, 2)->default(0);
                $table->json('summary')->nullable();
                $table->timestamp('snapshot_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['environment', 'created_at'], 'arkan_recon_runs_env_idx');
            });
        }

        if (! Schema::hasTable('arkan_reconciliation_discrepancies')) {
            Schema::create('arkan_reconciliation_discrepancies', function (Blueprint $table): void {
                $table->id();
                $table->string('fingerprint', 64)->unique();
                $table->uuid('last_run_id')->nullable();
                $table->string('environment', 20)->default('production');
                $table->string('severity', 20)->default('high');
                $table->string('domain', 48);
                $table->string('report_name', 120);
                $table->string('source_key', 120)->nullable();
                $table->string('target_id', 64)->nullable();
                $table->string('field_name', 80);
                $table->text('expected_value')->nullable();
                $table->text('actual_value')->nullable();
                $table->string('difference', 120)->nullable();
                $table->string('source_table', 80)->nullable();
                $table->string('target_table', 80)->nullable();
                $table->string('suspected_code_path', 190)->nullable();
                $table->string('lifecycle_status', 24)->default('new');
                $table->boolean('requires_code_fix')->default(false);
                $table->boolean('requires_resync')->default(true);
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
                $table->index(['environment', 'lifecycle_status', 'domain'], 'arkan_recon_disc_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_reconciliation_discrepancies');
        Schema::dropIfExists('arkan_reconciliation_runs');
    }
};
