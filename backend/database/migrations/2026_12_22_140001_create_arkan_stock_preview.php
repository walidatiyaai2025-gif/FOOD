<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_stock_preview', function (Blueprint $t) {
            $t->id();
            $t->string('environment', 20);
            $t->string('source_key', 64);
            $t->json('payload');
            $t->timestamp('observed_at');
            $t->unique(['environment', 'source_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_stock_preview');
    }
};
