<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Driver delivery adjustment (1.0.155): the assigned driver may record what
 * was actually delivered (partial delivery) and the final unit price for
 * this order only. Original order_items.quantity / unit_price are never
 * overwritten; delivered/final values live in their own columns and the
 * master product price is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('order_items', 'delivered_quantity')) {
                $table->decimal('delivered_quantity', 14, 3)->nullable();
            }
            if (! Schema::hasColumn('order_items', 'final_unit_price')) {
                $table->decimal('final_unit_price', 14, 3)->nullable();
            }
        });

        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'partial_delivery')) {
                $table->boolean('partial_delivery')->default(false);
            }
            if (! Schema::hasColumn('orders', 'pre_adjustment_grand_total')) {
                $table->decimal('pre_adjustment_grand_total', 14, 3)->nullable();
            }
            if (! Schema::hasColumn('orders', 'expected_collection_amount')) {
                $table->decimal('expected_collection_amount', 14, 3)->nullable();
            }
            if (! Schema::hasColumn('orders', 'delivery_adjustment_reason')) {
                $table->string('delivery_adjustment_reason', 500)->nullable();
            }
            if (! Schema::hasColumn('orders', 'delivery_adjusted_by_user_id')) {
                $table->unsignedBigInteger('delivery_adjusted_by_user_id')->nullable();
            }
            if (! Schema::hasColumn('orders', 'delivery_adjusted_at')) {
                $table->timestamp('delivery_adjusted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        $itemColumns = array_values(array_filter(
            ['delivered_quantity', 'final_unit_price'],
            static fn (string $column): bool => Schema::hasColumn('order_items', $column),
        ));
        if ($itemColumns !== []) {
            Schema::table('order_items', function (Blueprint $table) use ($itemColumns): void {
                $table->dropColumn($itemColumns);
            });
        }

        $orderColumns = array_values(array_filter(
            [
                'partial_delivery',
                'pre_adjustment_grand_total',
                'expected_collection_amount',
                'delivery_adjustment_reason',
                'delivery_adjusted_by_user_id',
                'delivery_adjusted_at',
            ],
            static fn (string $column): bool => Schema::hasColumn('orders', $column),
        ));
        if ($orderColumns !== []) {
            Schema::table('orders', function (Blueprint $table) use ($orderColumns): void {
                $table->dropColumn($orderColumns);
            });
        }
    }
};
