<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['market_products', 'market_sale_lines'] as $table) {
            if (! Schema::hasColumn($table, 'cost_minor')) {
                Schema::table($table, fn (Blueprint $columns) => $columns->unsignedBigInteger('cost_minor')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (['market_sale_lines', 'market_products'] as $table) {
            Schema::table($table, fn (Blueprint $columns) => $columns->dropColumn('cost_minor'));
        }
    }
};
