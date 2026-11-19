<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Doctor Bike-specific account data was a legacy deployment operation.
        // Keep its migration identity, but never seed it into a new store.
    }

    public function down(): void
    {
        // No tenant integration data is changed by this migration.
    }
};
