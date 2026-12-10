<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('store_invitations', function (Blueprint $table): void {
            $table->text('encrypted_mail_token')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('store_invitations', fn (Blueprint $table) => $table->dropColumn('encrypted_mail_token'));
    }
};
