<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('platform_sessions', function (Blueprint $table): void {
            $table->boolean('remember')->default(false);
            $table->timestamp('last_active_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('platform_sessions', function (Blueprint $table): void {
            $table->dropColumn(['remember', 'last_active_at']);
        });
    }
};
