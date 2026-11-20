<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        $schema = Schema::connection('platform');
        $schema->table('platform_users', function (Blueprint $table): void {
            $table->uuid('auth_version')->nullable();
            $table->boolean('can_write_support')->default(false);
        });
        foreach (DB::connection('platform')->table('platform_users')->pluck('id') as $id) {
            DB::connection('platform')->table('platform_users')->where('id', $id)->update(['auth_version' => (string) Str::uuid()]);
        }
        $schema->create('organization_memberships', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->restrictOnDelete();
            $table->string('role', 20)->default('owner');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['organization_id', 'platform_user_id'], 'organization_member_unique');
        });
        $schema->create('platform_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->cascadeOnDelete();
            $table->uuid('user_version');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        $schema->create('store_invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('invited_by')->constrained('platform_users')->restrictOnDelete();
            $table->string('email');
            $table->string('role', 20);
            $table->string('token_hash', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->foreignUuid('accepted_by')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->unsignedBigInteger('tenant_user_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
        $schema->create('support_access_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->restrictOnDelete();
            $table->foreignUuid('platform_session_id')->constrained('platform_sessions')->restrictOnDelete();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->text('reason');
            $table->boolean('read_only')->default(true);
            $table->text('write_reason')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
        $schema->table('platform_personal_access_tokens', function (Blueprint $table): void {
            $table->uuid('membership_id')->nullable()->change();
            $table->uuid('membership_version')->nullable()->change();
            $table->foreignUuid('platform_session_id')->nullable()->constrained('platform_sessions')->cascadeOnDelete();
            $table->foreignUuid('support_session_id')->nullable()->constrained('support_access_sessions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Destructive identity rollback needs an explicit data migration policy.
        throw new RuntimeException('Identity rollback is manual; preserve sessions, memberships and audit history.');
    }
};
