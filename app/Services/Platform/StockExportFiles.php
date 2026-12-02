<?php

namespace App\Services\Platform;

use App\Models\StockImageExport;
use App\Services\StockImagesZipExportService;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;

final class StockExportFiles
{
    public function assertOwned(string $path): void
    {
        $root = app(TenantFiles::class)->path('private/stock-image-exports');
        if (str_replace('\\', '/', dirname($path)) !== str_replace('\\', '/', $root)
            || ! preg_match('/^stock-images-[a-f0-9-]{36}\.zip$/D', basename($path)) || is_link($path)) {
            throw new TenantAccessDenied('stock_export_unavailable', 404);
        }
        app(TenantFiles::class)->path('private/stock-image-exports/'.basename($path));
    }

    public function processPending(): void
    {
        // TaskRuns already holds the store operation lock. Never launch a
        // legacy worker or deserialize unscoped database queue jobs.
        $export = StockImageExport::where('status', 'pending')->where('filters->_platform_store_uuid', app(TenantContext::class)->store()->id)->orderBy('id')->first();
        if ($export) {
            app(StockImagesZipExportService::class)->buildForExport($export);
        }
    }
}
