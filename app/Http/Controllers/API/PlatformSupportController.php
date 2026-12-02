<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\Platform\CustomerSupportImages;
use App\Services\Storefront\CustomerImages;
use App\Services\Storefront\SupportEngagement;
use App\Services\Support\SupportAccessService;
use App\Services\Support\SupportMessageManager;
use App\Services\Support\SupportPresenceService;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Store-customer inbox only. Private images; no employee threads or legacy broadcasts. */
final class PlatformSupportController extends Controller
{
    public function reaction(Request $request, string $conversation, string $message)
    {
        return $this->handle($request, $conversation, 'reaction', $message);
    }

    public function handle(Request $request, ?string $conversation = null, ?string $action = null, ?string $message = null)
    {
        $context = app(TenantContext::class);
        abort_unless(config('platform.mode') === 'platform' && $context->active() && $context->support() === null, 403);
        abort_unless($request->user() instanceof User && app(SupportAccessService::class)->canManageStore($request->user()), 403);
        if ($request->filled('source')) {
            abort_unless($request->input('source') === 'online_store' || $request->input('source') === 'all', 403);
        }
        if ($conversation === null) {
            $data = $request->validate(['status' => 'nullable|in:open,pending,closed', 'search' => 'nullable|string|max:100',
                'needs_reply' => 'nullable|boolean', 'assignment' => 'nullable|in:mine,unassigned', 'page' => 'nullable|integer|min:1|max:10000']);
            $rows = $this->threads()->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($data['search'] ?? null, fn ($q, $v) => $q->where('subject', 'like', '%'.$v.'%'))
                ->when($request->boolean('needs_reply'), fn ($q) => $q->whereNotNull('last_requester_message_at')
                    ->where(fn ($filter) => $filter->whereNull('last_support_message_at')->orWhereColumn('last_requester_message_at', '>', 'last_support_message_at')))
                ->when(($data['assignment'] ?? '') === 'mine', fn ($q) => $q->where('assigned_to_user_id', $request->user()->id))
                ->when(($data['assignment'] ?? '') === 'unassigned', fn ($q) => $q->whereNull('assigned_to_user_id'))
                ->orderByDesc('last_message_at')->orderByDesc('id')->paginate(20);

            return $this->response($context, ['can_manage_support' => true, 'can_manage_employee_support' => false,
                'can_manage_store_support' => true, 'conversations' => ['data' => $rows->map(fn ($row) => $this->thread($row)),
                    'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
        }
        $id = (int) $conversation;
        if ($request->isMethod('get')) {
            $row = $this->threads()->findOrFail($id);

            return $this->response($context, ['can_manage_support' => true, 'conversation' => $this->thread($row),
                'typing' => app(SupportEngagement::class)->typing($row, 'customer'),
                'messages' => ['data' => $row->messages()->orderByDesc('id')->limit(100)->get()->map(fn ($message) => $this->message($message))]]);
        }

        $images = app(CustomerImages::class);
        try {
            return DB::transaction(function () use ($request, $context, $id, $action, $images, $message) {
                $row = $this->threads()->lockForUpdate()->findOrFail($id);
                if (in_array($action, ['typing', 'presence', 'reaction'], true)) {
                    $item = app(SupportEngagement::class)->apply($request, $row, $request->user(), $action, true, $message === null ? null : (int) $message);

                    return $this->response($context, $item ? ['support_message' => $this->message($item)] : ['conversation' => $this->thread($row)]);
                }
                if ($action === 'messages') {
                    if (is_string($request->input('message'))) {
                        $request->merge(['message' => trim($request->input('message'))]);
                    }
                    $data = $request->validate(['message' => 'nullable|string|max:5000', 'client_message_id' => 'required|uuid',
                        'attachments' => 'nullable|array|max:1', 'attachments.*' => 'required|file|max:51200']);
                    abort_if(array_diff(array_keys($request->all()), array_keys($data)) !== [], 422);
                    $files = array_values($request->file('attachments', []));
                    abort_if(! filled($data['message'] ?? null) && $files === [], 422);
                    $data['client_message_id'] = strtolower($data['client_message_id']);
                    $existing = $row->messages()->where('client_message_id', $data['client_message_id'])->first();
                    abort_if(! $existing && $row->status === 'closed', 409);
                    abort_if(! $existing && SupportMessage::where('sender_type', 'support')->where('sender_user_id', $request->user()->id)
                        ->where('created_at', '>=', now()->subMinute())->count() >= 60, 429);
                    if ($files !== []) {
                        $owner = User::findOrFail($row->requester_user_id);
                        $receipt = $images->upload($context->store(), $owner, $files[0], $data['client_message_id'],
                            (int) $row->id, $data['message'] ?? null, supportActor: $request->user());
                        $message = $row->messages()->findOrFail($receipt['message']['id']);
                    } else {
                        $message = app(SupportMessageManager::class)->create($row, $request->user(), SupportMessage::SENDER_SUPPORT,
                            $data['message'], [], $data['client_message_id'], platformSupportText: true);
                    }
                    if (! $existing) {
                        app(SupportRealtime::class)->changed($context->store()->id, (int) $row->requester_user_id);
                    }

                    return $this->response($context, ['conversation' => $this->thread($row->fresh()),
                        'support_message' => $this->message($message), 'replayed' => $existing !== null], $existing ? 200 : 201);
                }
                if ($action === 'read') {
                    $data = $request->validate(['last_seen_message_id' => 'required|integer|min:1']);
                    $row->messages()->findOrFail($data['last_seen_message_id']);
                    $row->messages()->where('sender_type', 'store_customer')->where('id', '<=', $data['last_seen_message_id'])
                        ->whereNull('read_at')->update(['read_at' => now()]);
                    $row->update(['support_unread_count' => $row->messages()->where('sender_type', 'store_customer')->whereNull('read_at')->count()]);
                } elseif ($action === 'status') {
                    $data = $request->validate(['status' => 'required|in:open,pending,closed', 'assign_to_me' => 'sometimes|boolean']);
                    $row->update(['status' => $data['status'], 'closed_at' => $data['status'] === 'closed' ? now() : null,
                        'closed_by_user_id' => $data['status'] === 'closed' ? $request->user()->id : null,
                        'assigned_to_user_id' => ($data['assign_to_me'] ?? false) ? $request->user()->id : $row->assigned_to_user_id]);
                    app(SupportRealtime::class)->changed($context->store()->id, (int) $row->requester_user_id);
                } else {
                    abort(404);
                }

                return $this->response($context, ['conversation' => $this->thread($row->fresh())]);
            });
        } catch (\Throwable $error) {
            $images->rollbackFiles();
            throw $error;
        }
    }

    private function threads()
    {
        return SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE);
    }

    private function thread(SupportConversation $row): array
    {
        $customer = User::find($row->requester_user_id);

        return app(SupportPresenceService::class)->snapshot((int) $row->id) + ['id' => (int) $row->id, 'source' => 'online_store', 'context_type' => $row->context_type,
            'subject' => $row->subject, 'status' => $row->status, 'priority' => $row->priority,
            'requester_user_id' => (int) $row->requester_user_id, 'requester_name' => $customer?->name ?? '',
            'requester_email' => $customer?->email ?? '', 'requester_phone' => $customer?->phone ?? '',
            'requester_image_url' => '', 'product_context' => $row->context_snapshot,
            'last_message' => $row->last_message, 'last_message_at' => $row->last_message_at?->toIso8601String(),
            'requester_unread_count' => (int) $row->requester_unread_count, 'support_unread_count' => (int) $row->support_unread_count,
            'assigned_to_user_id' => $row->assigned_to_user_id, 'messages_count' => $row->messages()->count(), 'created_at' => $row->created_at?->toIso8601String()];
    }

    private function message(SupportMessage $row): array
    {
        return app(SupportEngagement::class)->reactions($row, (int) request()->user()->id) + ['id' => (int) $row->id, 'conversation_id' => (int) $row->support_conversation_id,
            'client_message_id' => $row->client_message_id, 'sender_type' => $row->sender_type,
            'sender_user_id' => (int) $row->sender_user_id, 'sender_name' => User::find($row->sender_user_id)?->name ?? '',
            'message_type' => $row->message_type, 'body' => $row->body,
            'attachments' => app(CustomerSupportImages::class)->attachments($row),
            'created_at' => $row->created_at?->toIso8601String()];
    }

    private function response(TenantContext $context, array $body, int $status = 200)
    {
        return response()->json(['store_id' => $context->store()->id] + $body, $status)
            ->header('X-Store-ID', $context->store()->id)->header('Cache-Control', 'no-store');
    }
}
