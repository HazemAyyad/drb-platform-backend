<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_addresses', fn (Blueprint $table) => $table->string('shiply_mode', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('partner_addresses', fn (Blueprint $table) => $table->dropColumn('shiply_mode'));
    }
};
