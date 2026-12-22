<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_current_stock_preview', function (Blueprint $t) {
            $t->id();
            $t->string('environment', 16);
            $t->unsignedBigInteger('source_item_id');
            $t->unsignedBigInteger('source_location_id');
            $t->boolean('is_car');
            $t->decimal('quantity', 18, 3);
            $t->string('source_location_code', 100)->nullable();
            $t->dateTime('observed_at');
            $t->unique(['environment', 'source_item_id', 'source_location_id', 'is_car'], 'arkan_stock_current_identity_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_current_stock_preview');
    }
};
