<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Canonical names used by Maintenance and Picture models/controllers.
        foreach ([['maintenance', 'reciept_time', 'receipt_time'], ['pictures', 'img', 'file']] as [$name, $old, $current]) {
            if (Schema::hasColumn($name, $old) && ! Schema::hasColumn($name, $current)) {
                Schema::table($name, fn (Blueprint $table) => $table->renameColumn($old, $current));
            }
        }

        // Fillable fields and query predicates already used by the current
        // models/APIs, but absent from the historical migration chain.
        $columns = [
            'debts' => ['bill_id' => 'id', 'return_id' => 'id'],
            'employee_orders' => ['extra_work_hours' => 'integer'],
            'file_boxes' => ['is_cancelled' => 'boolean'],
            'files' => ['is_canceled' => 'boolean'],
            'followups' => ['seller_id' => 'id', 'step' => 'integer'],
            'incoming_checks' => ['notes' => 'text'],
            'maintenance' => ['receipt_time' => 'time', 'seller_id' => 'id'],
            'papers' => ['is_cancelled' => 'boolean'],
            'partnerships' => ['customer_id' => 'id', 'seller_id' => 'id'],
            'pictures' => ['file' => 'string'],
            'projects' => ['payment_notes' => 'text'],
            'sub_employee_tasks' => ['employee_img' => 'longText'],
        ];
        foreach ($columns as $name => $definitions) {
            foreach ($definitions as $column => $type) {
                if (! Schema::hasColumn($name, $column)) {
                    Schema::table($name, function (Blueprint $table) use ($column, $type): void {
                        match ($type) {
                            'id' => $table->unsignedBigInteger($column)->nullable()->index(),
                            'boolean' => $table->boolean($column)->default(false),
                            default => $table->{$type}($column)->nullable(),
                        };
                    });
                }
            }
        }

        // Current models store multi-image/recurrence arrays in these fields;
        // varchar(255) truncates valid JSON lists. Widen without re-encoding data.
        $arrays = [
            'customers' => ['ID_image', 'license_image'],
            'debts' => ['receipt_image'],
            'employee_details' => ['document_img', 'employee_img'],
            'employee_tasks' => ['admin_img', 'employee_img', 'task_recurrence_time'],
            'expenses' => ['invoice_img'],
            'papers' => ['img'],
            'projects' => ['partnership_papers'],
            'sellers' => ['ID_image', 'license_image'],
            'special_tasks' => ['admin_img', 'task_recurrence_time'],
            'sub_employee_tasks' => ['admin_img'],
            'sub_tasks' => ['admin_img'],
        ];
        foreach ($arrays as $name => $columns) {
            foreach ($columns as $column) {
                if (in_array(Schema::getColumnType($name, $column), ['varchar', 'string'], true)) {
                    Schema::table($name, fn (Blueprint $table) => $table->longText($column)->nullable()->change());
                }
            }
        }
    }

    public function down(): void
    {
        // Preserve canonical fields and uploaded-media references on rollback.
        // Narrowing columns or removing these fields could destroy tenant data.
    }
};
