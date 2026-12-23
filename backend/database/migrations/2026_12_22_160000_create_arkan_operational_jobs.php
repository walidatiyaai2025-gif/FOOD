<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_operational_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('domain', 24);
            $t->unsignedBigInteger('source_id');
            $t->string('status', 24)->default('pending');
            $t->string('reason', 160)->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamps();
            $t->unique(['domain', 'source_id']);
            $t->index(['status', 'domain', 'id']);
        });
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE arkan_preview_rows ADD COLUMN operational_parent_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN source_table = 'wh_TransDetails' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.HeaderId')) AS UNSIGNED) ELSE NULL END) VIRTUAL, ADD INDEX arkan_preview_parent_idx (environment,source_table,operational_parent_id)");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('arkan_preview_rows', 'operational_parent_id')) {
            DB::statement('ALTER TABLE arkan_preview_rows DROP INDEX arkan_preview_parent_idx, DROP COLUMN operational_parent_id');
        }
        Schema::dropIfExists('arkan_operational_jobs');
    }
};
