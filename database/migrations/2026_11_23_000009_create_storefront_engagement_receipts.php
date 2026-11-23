<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_engagement_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_uuid');
            $table->char('actor_hash', 64);
            $table->char('visitor_hash', 64);
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->string('event_type', 24);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->timestamp('created_at');
            $table->unique(['store_uuid', 'actor_hash', 'client_request_id'], 'storefront_engagement_replay');
            $table->index(['store_uuid', 'visitor_hash', 'created_at'], 'storefront_engagement_rate');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_engagement_receipts');
    }
};
