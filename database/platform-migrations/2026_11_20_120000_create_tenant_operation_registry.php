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
        $schema->create('tenant_operation_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('idempotency_key', 100);
            $table->string('status', 20)->default('queued');
            $table->string('step', 60)->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->foreignUuid('owner_id')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->foreignUuid('backup_id')->nullable()->constrained('tenant_operation_runs')->restrictOnDelete();
            $table->string('error_code', 100)->nullable();
            $table->json('details')->nullable();
            $table->string('artifact_sha256', 64)->nullable();
            $table->unsignedBigInteger('artifact_bytes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamp('pruned_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'kind', 'idempotency_key'], 'tenant_operation_idempotency');
        });
        $schema->create('tenant_database_resources', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('operation_id')->unique()->constrained('tenant_operation_runs')->restrictOnDelete();
            $table->string('database_name', 64)->unique();
            $table->text('connection_config');
            $table->boolean('database_created')->default(false);
            $table->timestamps();
        });
        $schema->create('tenant_schema_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->unique()->constrained('stores')->restrictOnDelete();
            $table->string('source_sha256', 64);
            $table->unsignedInteger('migration_count');
            $table->timestamp('migrated_at');
            $table->timestamps();
        });
        $schema->create('store_brandings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->unique()->constrained('stores')->restrictOnDelete();
            $table->string('display_name');
            $table->string('primary_color', 7)->default('#2563EB');
            $table->string('secondary_color', 7)->default('#475569');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });
        $schema->create('platform_jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $schema->create('platform_failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['platform_failed_jobs', 'platform_jobs', 'store_brandings', 'tenant_schema_versions', 'tenant_database_resources', 'tenant_operation_runs'] as $table) {
            Schema::connection('platform')->dropIfExists($table);
        }
    }
};
