<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_cancellations', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->restrictOnDelete();
            $table->uuid('client_request_id');
            $table->char('revision', 64);
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'customer_cancellation_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_cancellations');
    }
};
