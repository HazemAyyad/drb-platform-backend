<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->create('market_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 140);
            $table->string('barcode', 40)->unique();
            $table->string('category', 80);
            $table->unsignedBigInteger('price_minor');
            $table->unsignedInteger('units_per_pack');
            $table->unsignedInteger('balance')->default(0);
            $table->mediumText('image')->nullable();
            $table->timestamps();
        });
        $this->create('market_shifts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('opening_minor');
            $table->string('opened_by', 36);
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('counted_minor')->nullable();
            $table->bigInteger('expected_minor')->nullable();
            $table->string('closed_by', 36)->nullable();
            $table->timestamp('closed_at')->nullable();
        });
        $this->create('market_register', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('shift_id')->nullable()->constrained('market_shifts');
        });
        DB::table('market_register')->insertOrIgnore(['id' => 1]);
        $this->create('market_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_id')->constrained('market_shifts');
            $table->string('actor', 36);
            $table->string('customer', 120)->nullable();
            $table->unsignedTinyInteger('discount');
            $table->unsignedBigInteger('total_minor');
            $table->unsignedBigInteger('change_minor')->default(0);
            $table->json('payments');
            $table->timestamp('created_at');
        });
        $this->create('market_sale_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained('market_sales');
            $table->foreignId('product_id')->constrained('market_products');
            $table->string('name', 140);
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_minor');
        });
        $this->create('market_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained('market_sales');
            $table->unsignedInteger('revision');
            $table->json('lines');
            $table->json('payments');
            $table->string('reason', 250);
            $table->string('actor', 36);
            $table->timestamps();
        });
        $this->create('market_return_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('return_id')->constrained('market_returns');
            $table->unsignedInteger('revision');
            $table->json('snapshot');
            $table->unique(['return_id', 'revision']);
        });
        $this->create('market_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('market_products');
            $table->integer('units');
            $table->string('kind', 24);
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('actor', 36);
            $table->json('details')->nullable();
            $table->timestamp('created_at');
        });
        $this->create('market_register_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_id')->constrained('market_shifts');
            $table->string('kind', 24);
            $table->unsignedBigInteger('reference_id');
            $table->bigInteger('cash_minor');
        });
        $this->create('market_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shift_id')->constrained('market_shifts');
            $table->string('actor', 36);
            $table->json('draft');
            $table->timestamp('created_at');
        });
        $this->create('market_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('actor', 36);
            $table->string('fingerprint', 64);
            $table->json('result');
        });
    }

    private function create(string $table, Closure $definition): void
    {
        // MySQL can commit earlier DDL even if a later table creation fails.
        if (! Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    public function down(): void
    {
        foreach (['operations', 'holds', 'register_entries', 'movements', 'return_revisions', 'returns',
            'sale_lines', 'sales', 'register', 'shifts', 'products'] as $table) {
            Schema::dropIfExists('market_'.$table);
        }
    }
};
