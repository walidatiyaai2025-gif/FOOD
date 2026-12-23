<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arkan_convergence_settings', function (Blueprint $t) {
            $t->string('environment')->primary();
            $t->boolean('customer_export')->default(false);
            $t->unsignedBigInteger('changed_by')->nullable();
            $t->timestamps();
        });
        Schema::create('arkan_customer_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('environment');
            $t->unsignedBigInteger('customer_id');
            $t->uuid('idempotency_key')->unique();
            $t->string('status')->default('blocked');
            $t->string('reason')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamps();
            $t->unique(['environment', 'customer_id']);
        });
        Schema::create('arkan_convergence_state', function (Blueprint $t) {
            $t->string('scope')->primary();
            $t->json('state');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arkan_convergence_state');
        Schema::dropIfExists('arkan_customer_outbox');
        Schema::dropIfExists('arkan_convergence_settings');
    }
};
