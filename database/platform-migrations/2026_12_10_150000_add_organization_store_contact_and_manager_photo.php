<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('platform');
        $schema->table('stores', function (Blueprint $table): void {
            $table->string('contact_phone', 32)->nullable();
            $table->string('contact_email')->nullable();
        });
        $schema->table('platform_users', function (Blueprint $table): void {
            $table->longText('photo_base64')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('platform');
        $schema->table('stores', fn (Blueprint $table) => $table->dropColumn(['contact_phone', 'contact_email']));
        $schema->table('platform_users', fn (Blueprint $table) => $table->dropColumn('photo_base64'));
    }
};
