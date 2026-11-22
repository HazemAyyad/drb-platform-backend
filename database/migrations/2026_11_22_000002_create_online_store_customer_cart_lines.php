<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_store_customer_cart_lines', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('listing_id')->constrained('online_store_listings')->cascadeOnDelete();
            $table->unsignedBigInteger('size_id')->nullable();
            $table->unsignedBigInteger('size_color_id')->nullable();
            $table->string('line_key', 80);
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'line_key'], 'oscc_owner_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_cart_lines');
    }
};
