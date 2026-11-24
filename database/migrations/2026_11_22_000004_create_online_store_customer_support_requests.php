<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits CREATE TABLE before subsequent FK statements. Recover
        // only an empty, structurally matching table from an interrupted run.
        if (Schema::hasTable('online_store_customer_support_requests')) {
            $this->resumeEmptyMysqlTable();

            return;
        }
        Schema::create('online_store_customer_support_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('store_uuid');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_request_id');
            $table->char('fingerprint', 64);
            $table->foreignId('support_conversation_id')->constrained('support_conversations', indexName: 'customer_support_conversation_fk')->restrictOnDelete();
            $table->foreignId('support_message_id')->constrained('support_messages', indexName: 'customer_support_message_fk')->restrictOnDelete();
            $table->boolean('resumed');
            $table->timestamps();
            $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'customer_support_request_identity');
        });
    }

    private function resumeEmptyMysqlTable(): void
    {
        $name = 'online_store_customer_support_requests';
        if (DB::getDriverName() !== 'mysql' || DB::table($name)->exists()
            || ! Schema::hasColumns($name, ['id', 'store_uuid', 'user_id', 'client_request_id',
                'fingerprint', 'support_conversation_id', 'support_message_id', 'resumed', 'created_at', 'updated_at'])) {
            throw new RuntimeException('Review the interrupted customer-support migration manually.');
        }
        $foreigns = Schema::getForeignKeys($name);
        foreach ([
            'user_id' => ['users', 'customer_support_user_fk', 'cascade'],
            'support_conversation_id' => ['support_conversations', 'customer_support_conversation_fk', 'restrict'],
            'support_message_id' => ['support_messages', 'customer_support_message_fk', 'restrict'],
        ] as $column => [$target, $indexName, $delete]) {
            $matching = array_values(array_filter($foreigns, static fn (array $foreign): bool => $foreign['columns'] === [$column]));
            if ($matching !== []) {
                if (count($matching) !== 1 || $matching[0]['foreign_table'] !== $target
                    || $matching[0]['foreign_columns'] !== ['id'] || strtolower($matching[0]['on_delete']) !== $delete) {
                    throw new RuntimeException('Unexpected customer-support foreign key.');
                }
            } else {
                Schema::table($name, static fn (Blueprint $table) =>
                    $table->foreign($column, $indexName)->references('id')->on($target)->onDelete($delete));
            }
        }
        if (! Schema::hasIndex($name, 'customer_support_request_identity', 'unique')) {
            Schema::table($name, static fn (Blueprint $table) =>
                $table->unique(['store_uuid', 'user_id', 'client_request_id'], 'customer_support_request_identity'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('online_store_customer_support_requests');
    }
};
