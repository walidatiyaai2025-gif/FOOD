<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('arkan_import_wizard_runs')) {
            Schema::create('arkan_import_wizard_runs', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('environment', 20)->default('production');
                $table->unsignedBigInteger('store_id')->nullable();
                $table->unsignedBigInteger('catalog_id')->nullable();
                $table->unsignedBigInteger('unit_id')->nullable();
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('status', 32)->default('draft');
                $table->string('current_step', 40)->default('connection_check');
                $table->json('step_states')->nullable();
                $table->json('preview_summary')->nullable();
                $table->json('mapping_config')->nullable();
                $table->json('cursor_state')->nullable();
                $table->json('result_summary')->nullable();
                $table->string('backup_ref', 120)->nullable();
                $table->decimal('progress_percent', 5, 2)->default(0);
                $table->unsignedInteger('processed_records')->default(0);
                $table->unsignedInteger('total_records')->default(0);
                $table->unsignedInteger('failed_records')->default(0);
                $table->string('last_error', 240)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('paused_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['environment', 'status'], 'arkan_wizard_env_status_idx');
                $table->index('created_at', 'arkan_wizard_created_idx');
            });
        }

        if (! Schema::hasTable('arkan_import_wizard_items')) {
            Schema::create('arkan_import_wizard_items', function (Blueprint $table): void {
                $table->id();
                $table->uuid('wizard_run_id');
                $table->string('domain', 40);
                $table->unsignedBigInteger('source_id');
                $table->string('status', 32)->default('pending');
                $table->string('error_code', 100)->nullable();
                $table->string('error_message', 240)->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamps();

                $table->unique(['wizard_run_id', 'domain', 'source_id'], 'arkan_wizard_item_uq');
                $table->index(['wizard_run_id', 'status'], 'arkan_wizard_item_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_import_wizard_items');
        Schema::dropIfExists('arkan_import_wizard_runs');
    }
};
