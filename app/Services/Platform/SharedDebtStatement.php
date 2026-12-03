<?php

namespace App\Services\Platform;

use App\Http\Controllers\DebtLedgerShareWebController;
use App\Models\Platform\Store;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\PlatformConnectionWarmup;
use App\Tenancy\StoreResolver;
use Illuminate\Http\Request;

final class SharedDebtStatement
{
    public function show(Request $request, string $slug, string $token)
    {
        abort_unless(config('platform.mode') === 'platform' && $request->isMethod('GET'), 404);
        abort_if($request->bearerToken() || $request->allFiles() !== [], 404);
        app(PlatformConnectionWarmup::class)->connect();
        $store = Store::where('slug', $slug)->firstOrFail();
        abort_if($request->hasHeader('X-Store-ID') && $request->header('X-Store-ID') !== $store->id, 404);
        app(StoreResolver::class)->requireStore($store);

        return app(StoreOperationLock::class)->run($store->id, fn () => app(TenantExecution::class)->runStorefront($store, function () use ($token) {
            // Render while the tenant connection/cache namespace is active.
            // The legacy URL stays closed; this capability exists only in this shop.
            $view = app(DebtLedgerShareWebController::class)->show($token);

            return response($view->render())->withHeaders(['Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer',
                'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; font-src 'self' data:; frame-ancestors 'none'"]);
        }));
    }
}
