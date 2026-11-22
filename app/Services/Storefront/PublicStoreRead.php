<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;
use Closure;
use Illuminate\Http\Request;

/** Guest catalog compatibility entry. Always read-only, never accepts a token. */
final class PublicStoreRead
{
    public function run(Request $request, string $slug, Closure $callback)
    {
        return app(StorefrontAccess::class)->run($request, $slug, $callback);
    }

    public static function identity(Store $store): array
    {
        return ['id' => $store->id, 'slug' => $store->slug, 'currency' => $store->currency, 'timezone' => $store->timezone];
    }
}
