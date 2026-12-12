<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'platform';

    public function up(): void
    {
        Schema::connection('platform')->create('platform_app_updates', function (Blueprint $table) {
            $table->string('platform', 12)->primary();
            $table->string('mode', 12);
            $table->string('latest_version', 32);
            $table->unsignedInteger('latest_build');
            $table->string('minimum_version', 32)->nullable();
            $table->unsignedInteger('minimum_build')->default(0);
            $table->text('url');
            $table->string('title', 100);
            $table->text('message');
            $table->timestamps();
        });
        Schema::connection('platform')->create('platform_app_versions', function (Blueprint $table) {
            $table->foreignUuid('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUuid('platform_user_id')->constrained('platform_users')->cascadeOnDelete();
            $table->uuid('installation');
            $table->string('platform', 12);
            $table->string('version', 32);
            $table->unsignedInteger('build');
            $table->timestamp('last_seen_at')->index();
            $table->primary(['store_id', 'platform_user_id', 'installation']);
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('platform_app_versions');
        Schema::connection('platform')->dropIfExists('platform_app_updates');
    }
};
