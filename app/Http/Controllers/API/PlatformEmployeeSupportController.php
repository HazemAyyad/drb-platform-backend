<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportMessageReaction;
use App\Services\Platform\EmployeeSupportWorkspace;
use App\Services\Support\SupportAccessService;
use App\Services\Support\SupportMessageManager;
use App\Services\Support\SupportPayloadService;
use App\Services\Support\SupportPresenceService;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Own employee threads or explicitly delegated technical support; no legacy events. */
final class PlatformEmployeeSupportController extends Controller
{
    public function reaction(Request $request, string $conversation, string $message)
    {
        return $this->handle($request, $conversation, 'reaction', $message);
    }

    public function handle(Request $request, ?string $conversation = null, ?string $action = null, ?string $message = null)
    {
        app(EmployeeSupportWorkspace::class)->authorize($request);
        $manager = app(SupportAccessService::class)->canManageEmployee($request->user());
        $query = SupportConversation::where('source', SupportConversation::SOURCE_EMPLOYEE);
        if (! $manager) {
            $query->where('employee_id', $request->user()->employee->id);
        }
        if ($request->filled('source')) {
            abort_unless(in_array($request->input('source'), ['employee', 'all'], true), 403);
        }
        if ($conversation === 'unread-count') {
            return $this->response(['unread_count' => (int) $query->sum($manager ? 'support_unread_count' : 'employee_unread_count')]);
        }
        if ($request->isMethod('get') && $conversation === null) {
            $data = $request->validate(['status' => 'nullable|in:open,pending,closed', 'search' => 'nullable|string|max:100',
                'needs_reply' => 'nullable|boolean', 'assignment' => 'nullable|in:mine,unassigned', 'page' => 'nullable|integer|min:1|max:10000']);
            $rows = $query->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                ->when($data['search'] ?? null, fn ($q, $v) => $q->where('subject', 'like', '%'.$v.'%'))
                ->when($request->boolean('needs_reply'), fn ($q) => $q->whereNotNull('last_requester_message_at')
                    ->where(fn ($filter) => $filter->whereNull('last_support_message_at')->orWhereColumn('last_requester_message_at', '>', 'last_support_message_at')))
                ->when(($data['assignment'] ?? '') === 'mine', fn ($q) => $q->where('assigned_to_user_id', $request->user()->id))
                ->when(($data['assignment'] ?? '') === 'unassigned', fn ($q) => $q->whereNull('assigned_to_user_id'))
                ->withCount('messages')->orderByDesc('last_message_at')->orderByDesc('id')->paginate(20);

            return $this->response(['can_manage_support' => $manager, 'can_manage_employee_support' => $manager,
                'can_manage_store_support' => false, 'conversations' => ['data' => $rows->map(fn ($row) => $this->thread($row)),
                    'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]]);
        }
        if ($request->isMethod('get')) {
            $row = $query->findOrFail((int) $conversation);
            $typing = Cache::get('employee-support:typing:'.$row->id.':'.($manager ? 'employee' : 'support'), []);

            return $this->response(['can_manage_support' => $manager, 'conversation' => $this->thread($row->loadCount('messages')),
                'typing' => is_array($typing) ? $typing : [], 'messages' => ['data' => $row->messages()->orderByDesc('id')->limit(100)->get()
                    ->map(fn ($item) => $this->message($item, $request))]]);
        }

        return DB::transaction(function () use ($request, $query, $conversation, $action, $message, $manager) {
            if ($conversation === null) {
                $data = $this->content($request, creating: true);
                abort_if(SupportConversation::where('source', 'employee')->where('created_by_user_id', $request->user()->id)
                    ->where('created_at', '>=', now()->subMinute())->count() >= 10, 429);
                $row = SupportConversation::create(['source' => 'employee', 'employee_id' => $request->user()->employee->id,
                    'created_by_user_id' => $request->user()->id, 'requester_user_id' => $request->user()->id, 'context_type' => 'general',
                    'subject' => $data['subject'] ?? null, 'priority' => 'normal', 'status' => 'open', 'employee_unread_count' => 0,
                    'requester_unread_count' => 0, 'support_unread_count' => 0]);
                $created = $this->send($row, $request, $data, false);

                return $this->response(['conversation' => $this->thread($row->fresh()->loadCount('messages')),
                    'support_message' => $this->message($created, $request)], 201);
            }
            $row = $query->lockForUpdate()->findOrFail((int) $conversation);
            if ($action === 'messages') {
                $data = $this->content($request);
                $existing = $row->messages()->where('client_message_id', strtolower($data['client_message_id']))->first();
                abort_if(! $existing && $row->status === 'closed', 409);
                abort_if(! $existing && $row->messages()->where('sender_user_id', $request->user()->id)
                    ->where('created_at', '>=', now()->subMinute())->count() >= 60, 429);
                $created = $this->send($row, $request, $data, $manager);

                return $this->response(['conversation' => $this->thread($row->fresh()->loadCount('messages')),
                    'support_message' => $this->message($created, $request), 'replayed' => $existing !== null], $existing ? 200 : 201);
            }
            if ($action === 'read') {
                $data = $request->validate(['last_seen_message_id' => 'required|integer|min:1']);
                $row->messages()->findOrFail($data['last_seen_message_id']);
                $senders = $manager ? ['employee'] : ['support'];
                $row->messages()->whereIn('sender_type', $senders)->where('id', '<=', $data['last_seen_message_id'])
                    ->whereNull('read_at')->update(['read_at' => now()]);
                $remaining = $row->messages()->whereIn('sender_type', $senders)->whereNull('read_at')->count();
                $row->update($manager ? ['support_unread_count' => $remaining] : ['employee_unread_count' => $remaining, 'requester_unread_count' => $remaining]);
            } elseif ($action === 'status') {
                $data = $request->validate(['status' => ['required', Rule::in(SupportConversation::STATUSES)], 'assign_to_me' => 'sometimes|boolean']);
                $row->update(['status' => $data['status'], 'closed_at' => $data['status'] === 'closed' ? now() : null,
                    'closed_by_user_id' => $data['status'] === 'closed' ? $request->user()->id : null,
                    'assigned_to_user_id' => ($data['assign_to_me'] ?? false) ? $request->user()->id : $row->assigned_to_user_id]);
                $this->changed($row);
            } elseif ($action === 'reaction') {
                $item = $row->messages()->findOrFail((int) $message);
                $data = $request->validate(['reaction' => ['nullable', Rule::in(['👍', '😂', '✅', '❌', '👎', '❤️', '😮'])]]);
                $key = ['support_message_id' => $item->id, 'user_id' => $request->user()->id];
                $previous = SupportMessageReaction::where($key)->value('reaction');
                if (empty($data['reaction'])) {
                    SupportMessageReaction::where($key)->delete();
                } else {
                    SupportMessageReaction::updateOrCreate($key, ['employee_detail_id' => $request->user()->employee?->id, 'reaction' => $data['reaction']]);
                    if ($previous !== $data['reaction']) {
                        app(\App\Tenancy\Runtime\PlatformSupportPush::class)->reaction($row, $item, $request->user());
                    }
                }
                $this->changed($row);

                return $this->response(['support_message' => $this->message($item->fresh(), $request)]);
            } elseif ($action === 'typing') {
                $data = $request->validate(['is_typing' => 'required|boolean']);
                $key = 'employee-support:typing:'.$row->id.':'.($manager ? 'support' : 'employee');
                $payload = ['is_typing' => (bool) $data['is_typing'], 'actor_name' => $request->user()->name,
                    'actor_type' => $manager ? 'support' : 'employee'];
                DB::afterCommit(fn () => Cache::put($key, $payload, 6));
                $this->changed($row);
            } elseif ($action === 'presence') {
                abort_unless($manager, 403);
                DB::afterCommit(fn () => app(SupportPresenceService::class)->touch($row->id));
            } else {
                abort(404);
            }

            return $this->response(['conversation' => $this->thread($row->fresh()->loadCount('messages'))]);
        });
    }

    private function content(Request $request, bool $creating = false): array
    {
        if (is_string($request->input('message'))) {
            $request->merge(['message' => trim($request->input('message'))]);
        }
        $rules = ['message' => 'nullable|string|max:5000', 'attachments' => 'nullable|array|max:10', 'attachments.*' => 'file|max:102400',
            'client_message_id' => ($creating ? 'nullable' : 'required').'|uuid'];
        if ($creating) {
            $rules['subject'] = 'nullable|string|max:255';
        }
        $data = $request->validate($rules);
        if (array_diff(array_keys($request->all()), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['request' => 'حقول الطلب غير مسموحة.']);
        }
        if (! filled($data['message'] ?? null) && ! $request->hasFile('attachments')) {
            throw ValidationException::withMessages(['message' => 'أرسل رسالة أو مرفقًا.']);
        }

        return $data;
    }

    private function send(SupportConversation $row, Request $request, array $data, bool $manager): SupportMessage
    {
        $clientId = isset($data['client_message_id']) ? strtolower($data['client_message_id']) : null;
        $existing = $clientId ? $row->messages()->where('client_message_id', $clientId)->exists() : false;
        $item = app(SupportMessageManager::class)->create($row, $request->user(), $manager ? 'support' : 'employee',
            $data['message'] ?? null, $request->file('attachments', []), $clientId, platformEmployee: true);
        if (! $existing) {
            $this->changed($row);
        }

        return $item;
    }

    private function changed(SupportConversation $row): void
    {
        app(SupportRealtime::class)->changed(app(TenantContext::class)->store()->id, (int) $row->requester_user_id, 'employee');
    }

    private function thread(SupportConversation $row): array
    {
        return array_replace(app(SupportPayloadService::class)->conversation($row), ['requester_image_url' => '']);
    }

    private function message(SupportMessage $row, Request $request): array
    {
        return array_replace(app(SupportPayloadService::class)->message($row, (int) $request->user()->id), ['sender_image_url' => '']);
    }

    private function response(array $body, int $status = 200)
    {
        $store = app(TenantContext::class)->store()->id;

        return response()->json(['status' => 'success', 'store_id' => $store] + $body, $status)
            ->header('X-Store-ID', $store)->header('Cache-Control', 'private, no-store');
    }
}
