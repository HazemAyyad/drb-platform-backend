<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_recovery', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('identity_hash', 64);
            $table->char('credential_hash', 64);
            $table->string('otp_hash');
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->uuid('verify_request_id')->nullable();
            $table->text('encrypted_proof')->nullable();
            $table->char('proof_hash', 64)->nullable()->unique();
            $table->timestamp('proof_expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->uuid('reset_request_id')->nullable();
            $table->char('completed_credential_hash', 64)->nullable();
            $table->timestamps();
            $table->index(['store_uuid', 'identity_hash', 'id'], 'customer_recovery_identity');
        });
        Schema::create('online_store_customer_recovery_outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('challenge_id')->unique()->constrained('online_store_customer_recovery')->cascadeOnDelete();
            $table->longText('encrypted_payload')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_recovery_outbox');
        Schema::dropIfExists('online_store_customer_recovery');
    }
};
