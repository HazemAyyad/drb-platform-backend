<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('organizations', function (Blueprint $table): void {
            $table->foreignUuid('new_store_plan_id')->nullable()->constrained('plans')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('organizations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('new_store_plan_id');
        });
    }
};
