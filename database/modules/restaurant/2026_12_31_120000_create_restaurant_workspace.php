<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->create('dining_tables', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->unsignedTinyInteger('capacity');
            $table->boolean('reserved')->default(false);
        });
        foreach (range(1, 12) as $number) {
            DB::table('dining_tables')->insertOrIgnore([
                'id' => $number, 'name' => 'طاولة '.$number,
                'capacity' => $number <= 4 ? 2 : ($number <= 10 ? 4 : 6),
            ]);
        }
        $this->create('dining_menu', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 140);
            $table->string('category', 80);
            $table->string('station', 24);
            $table->unsignedBigInteger('price_minor');
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->unsignedBigInteger('large_minor')->default(0);
            $table->unsignedBigInteger('extra_minor')->default(0);
            $table->boolean('active')->default(true);
            $table->mediumText('image')->nullable();
        });
        $this->create('dining_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('table_id')->nullable()->constrained('dining_tables');
            $table->string('channel', 16);
            $table->string('status', 16)->index();
            $table->unsignedInteger('revision');
            $table->json('lines');
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->unsignedBigInteger('paid_minor')->default(0);
            $table->unsignedTinyInteger('split_size')->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('delivered_at')->nullable()->index();
            $table->string('closed_by', 36)->nullable();
            $table->string('cancel_reason', 250)->nullable();
            $table->string('actor', 36);
            $table->timestamps();
        });
        $this->create('dining_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('dining_orders');
            $table->unsignedBigInteger('amount_minor');
            $table->string('method', 16);
            $table->string('actor', 36);
            $table->timestamp('created_at')->index();
        });
        $this->create('dining_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('dining_orders');
            $table->unsignedInteger('version');
            $table->string('kind', 16);
            $table->string('actor', 36);
            $table->json('details');
            $table->timestamp('created_at');
            $table->unique(['order_id', 'version']);
        });
        $this->create('dining_mutex', fn (Blueprint $table) => $table->unsignedTinyInteger('id')->primary());
        DB::table('dining_mutex')->insertOrIgnore(['id' => 1]);
        $this->create('dining_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('actor', 36);
            $table->string('fingerprint', 64);
            $table->json('result');
        });
    }

    private function create(string $table, Closure $definition): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    public function down(): void
    {
        foreach (['operations', 'mutex', 'order_events', 'payments', 'orders', 'menu', 'tables'] as $name) {
            Schema::dropIfExists('dining_'.$name);
        }
    }
};
