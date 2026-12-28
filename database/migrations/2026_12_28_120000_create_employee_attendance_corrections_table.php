<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('requested_by');
            $table->date('work_date');
            $table->dateTime('check_in_at');
            $table->dateTime('check_out_at');
            $table->string('reason', 1000);
            $table->string('status', 16)->default('pending');
            $table->char('before_hash', 64);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 1000)->nullable();
            $table->boolean('payroll_issued')->default(false);
            $table->timestamps();
            $table->index(['employee_id', 'status', 'work_date'], 'attendance_corrections_employee_status_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_attendance_corrections');
    }
};
