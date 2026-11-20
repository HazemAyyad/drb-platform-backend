<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('platform')->table('store_brandings', function (Blueprint $table): void {
            $table->boolean('customized')->default(false);
            $table->text('invoice_label')->nullable();
            // Small, validated raster logos travel with the public branding
            // envelope; no arbitrary remote URLs or tenant file access.
            $table->longText('logo_base64')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('platform')->table('store_brandings', function (Blueprint $table): void {
            $table->dropColumn(['customized', 'invoice_label', 'logo_base64']);
        });
    }
};
