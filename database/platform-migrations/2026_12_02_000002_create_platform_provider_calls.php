<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->create('platform_provider_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('store_id')->constrained('stores')->restrictOnDelete();
            $table->foreignUuid('connection_id')->constrained('platform_integration_connections')->restrictOnDelete();
            $table->string('environment', 32);
            $table->string('provider', 32);
            $table->unsignedInteger('connection_version');
            $table->uuid('operation_id');
            $table->char('step_hash', 64);
            $table->char('payload_hash', 64);
            $table->longText('encrypted_request');
            $table->longText('encrypted_result')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamps();
            $table->unique(['store_id', 'environment', 'provider', 'operation_id', 'step_hash'], 'platform_provider_request');
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('platform_provider_calls');
    }
};
