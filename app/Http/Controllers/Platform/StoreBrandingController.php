<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Platform\Store;
use App\Services\Platform\Branding;
use App\Services\Platform\PlatformApiContext;
use App\Services\Platform\StoreIdentity;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class StoreBrandingController extends Controller
{
    public function show(Request $request, string $store, PlatformApiContext $context, Branding $branding)
    {
        $member = app(StoreIdentity::class)->member($context->user, $store);

        return $this->response($request, $branding->payload($member->store), false);
    }

    public function publicShow(Request $request, string $slug, Branding $branding)
    {
        $store = Store::where('slug', $slug)->first();
        if (! $store) {
            throw new TenantAccessDenied('store_not_found', 404);
        }
        app(StoreResolver::class)->requireStore($store);

        return $this->response($request, $branding->payload($store), true);
    }

    public function update(Request $request, string $store, PlatformApiContext $context, Branding $branding)
    {
        // Authorize before parsing or decoding a potentially large logo.
        app(StoreIdentity::class)->member($context->user, $store, true);
        $data = $request->validate([
            'expected_version' => 'required|integer|min:1', 'customized' => 'required|boolean',
            'display_name' => 'required|string|max:100',
            'primary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/D'],
            'secondary_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/D'],
            'invoice_label' => 'nullable|string|max:160',
            'logo_base64' => 'nullable|string|max:262144', 'remove_logo' => 'sometimes|boolean',
        ]);

        return response()->json(['branding' => $branding->update($context, $store, $data)])
            ->header('Cache-Control', 'no-store');
    }

    private function response(Request $request, array $data, bool $public)
    {
        $etag = '"branding-'.$data['store_id'].'-'.$data['version'].'"';
        $response = $request->header('If-None-Match') === $etag
            ? response('', 304) : response()->json(['branding' => $data]);

        return $response->header('ETag', $etag)->header('Cache-Control', $public
            ? 'public, max-age=60, must-revalidate' : 'private, no-cache');
    }
}
