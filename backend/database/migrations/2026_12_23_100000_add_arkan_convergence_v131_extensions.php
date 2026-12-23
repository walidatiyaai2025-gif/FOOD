<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('arkan_customer_item_prices')) {
            Schema::create('arkan_customer_item_prices', function (Blueprint $table): void {
                $table->id();
                $table->string('environment', 20)->default('production');
                $table->unsignedBigInteger('source_id')->nullable();
                $table->unsignedBigInteger('source_customer_id');
                $table->unsignedBigInteger('source_item_id');
                $table->unsignedTinyInteger('package_number')->default(1);
                $table->decimal('item_price', 14, 3);
                $table->decimal('discount_percent', 8, 3)->nullable();
                $table->unsignedBigInteger('b2b_customer_id')->nullable();
                $table->unsignedBigInteger('product_id')->nullable();
                $table->timestamp('observed_at');
                $table->timestamps();

                $table->unique(
                    ['source_customer_id', 'source_item_id', 'package_number'],
                    'arkan_cust_item_price_uq'
                );
                $table->index(
                    ['b2b_customer_id', 'product_id', 'package_number'],
                    'arkan_cust_item_price_native_idx'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_customer_item_prices');
    }
};
