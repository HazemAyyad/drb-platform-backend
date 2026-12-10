<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_mail_outbox', function (Blueprint $table): void {
            $table->string('category', 24)->default('notification');
            $table->index(['category', 'status', 'created_at'], 'platform_mail_category_index');
        });
    }

    public function down(): void
    {
        Schema::table('platform_mail_outbox', function (Blueprint $table): void {
            $table->dropIndex('platform_mail_category_index');
            $table->dropColumn('category');
        });
    }
};
