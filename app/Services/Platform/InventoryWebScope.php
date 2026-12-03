<?php

namespace App\Services\Platform;

use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\Platform\Store;
use App\Models\Product;
use App\Models\User;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Local inventory roles stay local; they never acquire platform membership. */
final class InventoryWebScope
{
    public function handle(Request $request, string $slug, Closure $next)
    {
        abort_unless(config('platform.mode') === 'platform', 404);
        abort_if($request->bearerToken() || ! in_array($request->method(), ['GET', 'POST', 'HEAD'], true), 403);
        $store = Store::where('slug', $slug)->firstOrFail();
        app(StoreResolver::class)->requireStore($store);
        abort_if($request->hasHeader('X-Store-ID') && $request->header('X-Store-ID') !== $store->id, 403);
        $keys = ['session.driver', 'session.cookie', 'session.path', 'session.secure', 'session.same_site'];
        $before = [];
        foreach ($keys as $key) {
            $before[$key] = config($key);
        }
        $defaults = URL::getDefaultParameters();
        try {
            config()->set('session.driver', 'file');
            config()->set('session.cookie', 'rp_inventory_'.str_replace('-', '', $store->id));
            config()->set('session.path', '/s/'.$slug.'/inventory');
            config()->set('session.secure', ! app()->environment('testing'));
            config()->set('session.same_site', 'strict');
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            URL::defaults(['slug' => $slug]);

            return app(StoreOperationLock::class)->run($store->id, fn () => app(TenantExecution::class)->runStorefront($store, function ($db) use ($request, $next, $store) {
                $db->beginTransaction();
                $committed = false;
                try {
                    $response = $next($request);
                    if ($response->getStatusCode() < 400) {
                        $product = $request->route()?->parameter('product');
                        if ($request->isMethod('POST') && $product instanceof Product && $request->user() instanceof User
                            && OnlineStoreListing::where('product_id', $product->id)->exists()) {
                            app(ProductCatalog::class)->sync($product->fresh(), $request->user(), publish: false);
                        }
                        $db->commit();
                        $committed = true;
                    }
                    if ($response instanceof JsonResponse) {
                        $data = $response->getData(true);
                        $walk = function ($value, $key = '') use (&$walk, $store) {
                            if (is_array($value)) {
                                foreach ($value as $k => $v) {
                                    $value[$k] = $walk($v, is_string($k) ? $k : $key);
                                }

return $value;
                            }
                            if (is_string($value) && in_array($key, ['image', 'image_url', 'imageUrl', 'inventory_web_image'], true)) {
                                $relative = app(ImportedMedia::class)->reference($value) ?? app(PublicProductImages::class)->reference($value);
                                if (! $relative) {
                                    return '';
                                }

                                return rtrim(config('app.url'), '/').'/s/'.$store->slug.'/inventory/media/'.rtrim(strtr(base64_encode($relative), '+/', '-_'), '=');
                            }

                            return $value;
                        };
                        $response->setData($walk($data));
                    }
                    foreach (['X-Store-ID' => $store->id, 'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'same-origin', 'X-Frame-Options' => 'DENY'] as $key => $value) {
                        $response->headers->set($key, $value);
                    }

                    return $response;
                } finally {
                    if ($db->transactionLevel()) {
                        $db->rollBack();
                    }
                    app(EmployeePrivateMedia::class)->finish($committed);
                }
            }, readOnly: false));
        } finally {
            app('session')->forgetDrivers();
            app()->forgetInstance('session.store');
            foreach ($before as $key => $value) {
                config()->set($key, $value);
            }
            URL::defaults(['slug' => $defaults['slug'] ?? null]);
        }
    }

    public function asset(Request $request,string $file)
    {
        abort_unless(config('platform.mode') === 'platform' && in_array($file,['portal.css','workflow.css','portal.js'],true),404);
        $path=public_path('inventory-web/'.$file);
        abort_unless(is_file($path) && !is_link($path),404);
        return response()->file($path,['Content-Type'=>str_ends_with($file,'.css') ? 'text/css; charset=UTF-8' : 'application/javascript; charset=UTF-8','X-Content-Type-Options'=>'nosniff']);
    }

    public function media(Request $request, string $reference)
    {
        $relative = base64_decode(strtr($reference, '-_', '+/'), true);
        abort_unless(is_string($relative) && strlen($relative) < 1500, 404);
        $path = str_starts_with($relative, 'ImportedAssets/') ? app(ImportedMedia::class)->path($relative) : app(PublicProductImages::class)->path($relative);
        abort_unless(is_file($path) && ! is_link($path) && str_starts_with((string) mime_content_type($path), 'image/') && ! str_ends_with($path, '.svg'), 404);

        return response()->file($path,['Content-Type' => mime_content_type($path), 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
