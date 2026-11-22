<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->char('credential_hash', 64);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
            $table->index(['store_uuid', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_sessions');
    }
};
