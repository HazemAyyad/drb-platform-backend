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
        $schema->create('platform_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone', 40)->nullable();
            $table->string('password');
            $table->string('status', 20)->default('active')->index();
            $table->boolean('is_super_admin')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
        $schema->create('organizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('billing_email')->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });
        $schema->create('stores', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('business_type', 30)->default('retail');
            $table->string('timezone', 80)->default('Asia/Hebron');
            $table->string('currency', 3)->default('ILS');
            $table->string('status', 30)->default('draft')->index();
            $table->string('database_name')->nullable();
            $table->timestamps();
        });
        $schema->create('plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('code', 80)->unique();
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->string('currency', 3)->default('ILS');
            $table->string('billing_interval', 20)->default('month');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        $schema->create('plan_features', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('value', 1000);
            $table->timestamps();
            $table->unique(['plan_id', 'key']);
        });
        $schema->create('subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('status', 30)->default('trial')->index();
            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'status']);
        });
        $schema->create('subscription_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->foreignUuid('actor_id')->nullable()->constrained('platform_users')->nullOnDelete();
            $table->string('action', 40);
            $table->json('changes');
            $table->timestamps();
        });
        $schema->create('platform_audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('actor_id')->nullable()->constrained('platform_users')->nullOnDelete();
            $table->string('action', 80)->index();
            $table->string('subject_type', 80)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        foreach (['platform_audit_logs', 'subscription_events', 'subscriptions', 'plan_features', 'plans', 'stores', 'organizations', 'platform_users'] as $table) {
            Schema::connection('platform')->dropIfExists($table);
        }
    }
};
