<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_images', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users');
            $table->string('kind', 16);
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->unsignedBigInteger('support_conversation_id')->nullable();
            $table->unsignedBigInteger('support_message_id')->nullable();
            $table->string('path');
            $table->string('mime', 32);
            $table->unsignedInteger('bytes');
            $table->char('sha256', 64);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'kind', 'client_request_id'], 'customer_image_request_unique');
            $table->index(['user_id', 'support_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_images');
    }
};
