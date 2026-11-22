<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_checkout_quotes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->json('payload');
            $table->char('fingerprint', 64);
            $table->timestamp('expires_at')->index();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->restrictOnDelete();
            $table->timestamps();
            $table->index(['store_uuid', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_checkout_quotes');
    }
};
