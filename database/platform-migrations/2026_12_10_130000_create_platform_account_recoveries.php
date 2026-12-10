<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->create('platform_account_recoveries', function (Blueprint $table): void {
            $table->foreignUuid('platform_user_id')->primary()->constrained('platform_users')->cascadeOnDelete();
            $table->uuid('user_version');
            $table->string('identity_hash', 64);
            $table->string('code_hash');
            $table->text('encrypted_code')->nullable();
            $table->string('status', 16)->index();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->dropIfExists('platform_account_recoveries');
    }
};
