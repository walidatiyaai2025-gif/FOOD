<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Additive ack metadata for manually verified Arkan documents. No Arkan writer. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('arkan_order_outbox')) {
            return;
        }
        Schema::table('arkan_order_outbox', function (Blueprint $table): void {
            if (! Schema::hasColumn('arkan_order_outbox', 'arkan_document_reference')) {
                $table->string('arkan_document_reference', 120)->nullable();
            }
            if (! Schema::hasColumn('arkan_order_outbox', 'attempts')) {
                $table->unsignedInteger('attempts')->default(0);
            }
            if (! Schema::hasColumn('arkan_order_outbox', 'last_attempt_at')) {
                $table->timestamp('last_attempt_at')->nullable();
            }
            if (! Schema::hasColumn('arkan_order_outbox', 'transferred_at')) {
                $table->timestamp('transferred_at')->nullable();
            }
            if (! Schema::hasColumn('arkan_order_outbox', 'transferred_by')) {
                $table->unsignedBigInteger('transferred_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('arkan_order_outbox')) {
            return;
        }
        $columns = array_values(array_filter(
            ['arkan_document_reference', 'attempts', 'last_attempt_at', 'transferred_at', 'transferred_by'],
            fn (string $c): bool => Schema::hasColumn('arkan_order_outbox', $c),
        ));
        if ($columns !== []) {
            Schema::table('arkan_order_outbox', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
