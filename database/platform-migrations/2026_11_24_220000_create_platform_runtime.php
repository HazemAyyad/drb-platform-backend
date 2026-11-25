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
        $schema->create('platform_runtime_stores', function (Blueprint $table) {
            $table->foreignUuid('store_id')->primary()->constrained('stores')->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->json('tasks');
            $table->timestamps();
        });
        $schema->create('platform_task_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('task', 100);
            $table->char('dedupe_hash', 64);
            $table->char('payload_hash', 64);
            $table->longText('encrypted_payload');
            $table->string('status', 24)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 100)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'environment', 'task', 'dedupe_hash'], 'platform_task_deduplication');
            $table->index(['status', 'created_at']);
        });
        $schema->create('platform_integration_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('provider', 32);
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->longText('encrypted_settings');
            $table->timestamps();
            $table->unique(['store_id', 'environment', 'provider'], 'platform_integration_binding');
        });
        $schema->create('platform_integration_routes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('connection_id')->constrained('platform_integration_connections')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('provider', 32);
            $table->char('identifier_hash', 64);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
            $table->unique(['environment', 'provider', 'identifier_hash'], 'platform_webhook_route');
        });
        $schema->create('platform_webhook_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('connection_id')->constrained('platform_integration_connections')->restrictOnDelete();
            $table->foreignUuid('task_run_id')->nullable()->constrained('platform_task_runs')->restrictOnDelete();
            $table->string('environment', 32);
            $table->char('event_hash', 64);
            $table->char('payload_hash', 64);
            $table->timestamps();
            $table->unique(['connection_id', 'environment', 'event_hash'], 'platform_webhook_event');
        });
        $schema->create('platform_push_apps', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->nullable()->constrained('stores')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('audience', 20);
            $table->string('platform', 12);
            $table->string('application_id', 180);
            $table->string('firebase_project_id', 120);
            $table->boolean('enabled')->default(false);
            $table->timestamps();
            $table->unique(['environment', 'platform', 'application_id'], 'platform_push_application');
        });
        $schema->create('platform_push_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('app_id')->constrained('platform_push_apps')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('actor_kind', 20);
            $table->string('actor_id', 64);
            $table->string('auth_binding', 64);
            $table->char('installation_hash', 64);
            $table->char('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['app_id', 'store_id', 'installation_hash'], 'platform_push_installation');
        });
    }

    public function down(): void
    {
        foreach (['platform_push_devices', 'platform_push_apps', 'platform_webhook_receipts',
            'platform_integration_routes', 'platform_integration_connections', 'platform_task_runs', 'platform_runtime_stores'] as $table) {
            Schema::connection('platform')->dropIfExists($table);
        }
    }
};
