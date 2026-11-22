<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_address_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->foreignId('address_id')->constrained('partner_addresses')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'customer_address_request_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_address_requests');
    }
};
