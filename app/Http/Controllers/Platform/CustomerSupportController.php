<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\SupportConversation;
use App\Models\User;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\CustomerSupport;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Services\Storefront\SupportEngagement;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustomerSupportController extends Controller
{
    public function reaction(Request $request, string $slug, string $conversation, string $message)
    {
        return $this->handle($request, $slug, $conversation, 'reaction', $message);
    }

    public function handle(Request $request, string $slug, ?string $conversation = null, ?string $action = null, ?string $message = null)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $conversation, $action, $message) {
            if (! config('platform.storefront_support_enabled')) {
                throw new TenantAccessDenied('customer_support_unavailable', 503);
            }
            $current = app(CustomerSessions::class)->current($request, $store);
            $actor = User::findOrFail($current['user']['id']);
            $service = app(CustomerSupport::class);
            if ($request->isMethod('post') && in_array($action, ['typing', 'presence', 'reaction'], true)) {
                $thread = SupportConversation::where('source', 'online_store')->where('requester_user_id', $actor->id)->lockForUpdate()->findOrFail((int) $conversation);
                $item = app(SupportEngagement::class)->apply($request, $thread, $actor, $action, false, $message === null ? null : (int) $message);

                return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id] + ($action === 'reaction' ? $service->show($actor, (int) $conversation) : ['conversation_id' => (int) $conversation]));
            }
            $rules = $request->isMethod('get') ? ['before_id' => 'nullable|integer|min:1']
                : ($action === 'read' ? ['last_seen_message_id' => 'required|integer|min:1']
                    : ['message' => 'required|string|min:1|max:5000', 'client_message_id' => 'required|uuid']);
            if ($request->isMethod('post') && $conversation === null) {
                $rules += ['context_type' => 'required|in:general,product', 'listing_id' => 'required_if:context_type,product|prohibited_unless:context_type,product|integer|min:1'];
            }
            if (array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
                throw ValidationException::withMessages(['request' => ['Unsupported customer support fields.']]);
            }
            if (is_string($request->input('message'))) {
                $request->merge(['message' => trim($request->input('message'))]);
            }
            $data = $request->validate($rules);
            if (isset($data['client_message_id'])) {
                $data['client_message_id'] = strtolower($data['client_message_id']);
            }
            $payload = match (true) {
                $request->isMethod('get') && $conversation === null => $service->index($actor, isset($data['before_id']) ? (int) $data['before_id'] : null),
                $request->isMethod('get') => $service->show($actor, (int) $conversation, isset($data['before_id']) ? (int) $data['before_id'] : null),
                $conversation === null => $service->create($store, $actor, $data),
                $action === 'read' => $service->read($actor, (int) $conversation, (int) $data['last_seen_message_id']),
                default => $service->send($actor, (int) $conversation, $data),
            };

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id] + $payload,
                isset($payload['replayed']) && ! $payload['replayed'] ? 201 : 200);
        }, customer: true, write: ! $request->isMethod('get'));
    }
}
