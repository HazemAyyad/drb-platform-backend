<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['organization_registrations', 'organizations'] as $table) {
            Schema::connection('platform')->table($table, function (Blueprint $blueprint): void {
                $blueprint->string('preferred_business_type', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['organization_registrations', 'organizations'] as $table) {
            Schema::connection('platform')->table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('preferred_business_type');
            });
        }
    }
};
