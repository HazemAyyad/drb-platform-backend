<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('online_store_customer_cart_merges', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->unsignedBigInteger('user_id');
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'storefront_cart_merge_owner_request');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_cart_merges');
    }
};
