<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_review_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->foreignId('online_store_review_id')->constrained('online_store_reviews', indexName: 'customer_review_request_review_fk')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'customer_review_request_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_review_requests');
    }
};
