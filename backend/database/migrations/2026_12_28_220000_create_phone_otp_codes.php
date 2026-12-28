<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('phone_otp_codes')) {
            return;
        }
        Schema::create('phone_otp_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('phone_e164', 24)->index();
            $table->string('app', 16);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->string('request_ip_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['phone_e164', 'app', 'consumed_at'], 'phone_otp_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_otp_codes');
    }
};
