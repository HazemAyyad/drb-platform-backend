<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->create('store_app_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('store_id')->unique();
            $table->uuid('requested_by');
            $table->uuid('reviewed_by')->nullable();
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('latest_build_number')->default(0);
            $table->json('details');
            $table->json('branding_snapshot')->nullable();
            $table->string('android_id', 180)->nullable()->unique();
            $table->string('ios_id', 180)->nullable()->unique();
            $table->text('review_note')->nullable();
            $table->timestamps();
            $table->foreign('store_id')->references('id')->on('stores')->restrictOnDelete();
        });
        Schema::connection('platform')->create('store_app_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id')->index();
            $table->uuid('actor_id');
            $table->string('status', 32);
            $table->unsignedInteger('version');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->foreign('request_id')->references('id')->on('store_app_requests')->restrictOnDelete();
            $table->unique(['request_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('store_app_events');
        Schema::connection('platform')->dropIfExists('store_app_requests');
    }
};
