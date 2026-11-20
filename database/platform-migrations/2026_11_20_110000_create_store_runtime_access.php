<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        $schema = Schema::connection('platform');
        $schema->table('stores', function (Blueprint $table): void {
            $table->text('connection_config')->nullable();
            $table->unique('database_name');
        });
        $schema->create('store_memberships', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->restrictOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->unsignedBigInteger('tenant_user_id');
            $table->string('role', 30);
            $table->string('status', 30)->default('active');
            $table->uuid('auth_version');
            $table->timestamps();
            $table->unique(['platform_user_id', 'store_id']);
            $table->unique(['store_id', 'tenant_user_id']);
        });
        $schema->create('platform_personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->cascadeOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('membership_id')->constrained('store_memberships')->cascadeOnDelete();
            $table->uuid('membership_version');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('platform');
        $schema->dropIfExists('platform_personal_access_tokens');
        $schema->dropIfExists('store_memberships');
        $schema->table('stores', function (Blueprint $table): void {
            $table->dropUnique(['database_name']);
            $table->dropColumn('connection_config');
        });
    }
};
