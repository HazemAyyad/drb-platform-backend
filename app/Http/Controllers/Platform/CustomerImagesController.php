<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Storefront\CustomerImages;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustomerImagesController extends Controller
{
    public function start(Request $request, string $slug)
    {
        return $this->handle($request, $slug, newSupport: true);
    }

    public function show(Request $request, string $slug, string $image)
    {
        return $this->handle($request, $slug, image: $image);
    }

    public function handle(Request $request, string $slug, ?string $conversation = null, ?string $image = null, bool $newSupport = false)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }
        $images = app(CustomerImages::class);
        $upload = $request->isMethod('post');
        try {
            return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $conversation, $image, $images, $upload, $newSupport) {
                if (! config('platform.storefront_images_enabled') || $upload && ! config($conversation === null && ! $newSupport ? 'platform.storefront_profile_enabled' : 'platform.storefront_support_enabled')) {
                    throw new TenantAccessDenied('customer_images_unavailable', 503);
                }
                $session = app(CustomerSessions::class)->current($request, $store);
                $actor = User::findOrFail($session['user']['id']);
                $rules = $upload ? ['image' => 'required|file|max:'.($conversation === null && ! $newSupport ? '5120' : '51200'), 'client_request_id' => 'required|uuid', ...($conversation === null && ! $newSupport ? [] : ['message' => 'nullable|string|max:5000']), ...($newSupport ? ['listing_id' => 'nullable|integer|min:1'] : [])] : [];
                if (array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
                    throw ValidationException::withMessages(['request' => ['Unsupported private image fields.']]);
                }
                $data = $request->validate($rules);
                if (! $upload) {
                    return $images->content($store, $actor, (string) $image);
                }
                $payload = $images->upload($store, $actor, $request->file('image'), strtolower($data['client_request_id']), $conversation === null ? null : (int) $conversation, $data['message'] ?? null, $newSupport, isset($data['listing_id']) ? (int) $data['listing_id'] : null);

                return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id, 'client_request_id' => strtolower($data['client_request_id'])] + $payload, $payload['replayed'] ? 200 : 201);
            }, customer: true, write: $upload, imageUpload: $upload);
        } catch (\Throwable $error) {
            $images->rollbackFiles();
            throw $error;
        }
    }
}
