<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_push_outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->string('environment', 32);
            $table->text('encrypted_payload');
            $table->timestamp('expires_at');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('created_at');
            $table->index(['dispatched_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_push_outbox');
    }
};
