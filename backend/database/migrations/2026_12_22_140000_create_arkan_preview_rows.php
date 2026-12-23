<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_preview_rows', function (Blueprint $t) {
            $t->id();
            $t->string('environment', 20);
            $t->string('source_table', 80);
            $t->unsignedBigInteger('source_id');
            $t->json('payload');
            $t->timestamp('observed_at');
            $t->unique(['environment', 'source_table', 'source_id'], 'arkan_preview_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_preview_rows');
    }
};
