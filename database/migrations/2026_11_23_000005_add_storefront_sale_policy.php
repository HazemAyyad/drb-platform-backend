<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_store_settings', function (Blueprint $table) {
            $table->string('sales_mode', 16)->default('both');
        });
        Schema::table('online_store_listings', function (Blueprint $table) {
            $table->boolean('retail_enabled')->default(true);
            $table->boolean('wholesale_enabled')->default(true);
            $table->unsignedSmallInteger('wholesale_min_quantity')->nullable();
            $table->string('wholesale_eligibility', 32)->default('approved_accounts');
        });
    }

    public function down(): void
    {
        Schema::table('online_store_listings', function (Blueprint $table) {
            $table->dropColumn(['retail_enabled', 'wholesale_enabled', 'wholesale_min_quantity', 'wholesale_eligibility']);
        });
        Schema::table('online_store_settings', fn (Blueprint $table) => $table->dropColumn('sales_mode'));
    }
};
