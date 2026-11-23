<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('online_store_listings', function (Blueprint $table) {
            $table->unsignedSmallInteger('minimum_sale_quantity')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('online_store_listings', function (Blueprint $table) {
            $table->dropColumn('minimum_sale_quantity');
        });
    }
};
