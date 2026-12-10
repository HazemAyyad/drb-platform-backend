<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->create('organization_registrations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('owner_name');
            $table->string('organization_name');
            $table->string('password_hash');
            $table->string('code_hash');
            $table->text('encrypted_code')->nullable();
            $table->string('status', 16)->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('organization_registrations');
    }
};
