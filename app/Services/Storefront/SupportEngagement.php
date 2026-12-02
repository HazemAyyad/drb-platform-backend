<?php

namespace App\Services\Storefront;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\SupportMessageReaction;
use App\Models\User;
use App\Services\Support\SupportPresenceService;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Called only after the staff permission or customer ownership boundary. */
final class SupportEngagement
{
    public function typing(SupportConversation $thread, string $side): array
    {
        $value = Cache::get('customer-support:typing:'.$thread->id.':'.$side, []);

        return is_array($value) ? $value : [];
    }

    public function apply(Request $request, SupportConversation $thread, User $actor, string $action, bool $staff, ?int $message = null): ?SupportMessage
    {
        abort_unless($thread->source === SupportConversation::SOURCE_ONLINE_STORE, 404);
        $allowed = match ($action) {
            'reaction' => ['reaction'], 'typing' => ['is_typing'], 'presence' => [], default => []
        };
        abort_if(array_diff(array_keys($request->all()), $allowed) !== [], 422);
        if ($action === 'reaction') {
            $data = $request->validate(['reaction' => ['nullable', Rule::in(['👍', '😂', '✅', '❌', '👎', '❤️', '😮'])]]);
            $item = $thread->messages()->findOrFail($message);
            $key = ['support_message_id' => $item->id, 'user_id' => $actor->id];
            if (empty($data['reaction'])) {
                SupportMessageReaction::where($key)->delete();
            } else {
                SupportMessageReaction::updateOrCreate($key, ['employee_detail_id' => null, 'reaction' => $data['reaction']]);
            }
        } elseif ($action === 'typing') {
            $data = $request->validate(['is_typing' => 'required|boolean']);
            $key = 'customer-support:typing:'.$thread->id.':'.($staff ? 'support' : 'customer');
            $payload = ['is_typing' => (bool) $data['is_typing'], 'actor_name' => $actor->name, 'actor_type' => $staff ? 'support' : 'store_customer'];
            DB::afterCommit(fn () => Cache::put($key, $payload, 6));
        } elseif ($action === 'presence') {
            if ($staff) {
                DB::afterCommit(fn () => app(SupportPresenceService::class)->touch($thread->id));
            } else {
                $actor->forceFill(['last_seen_at' => now()])->save();
            }
        } else {
            abort(404);
        }
        app(SupportRealtime::class)->changed(app(TenantContext::class)->store()->id, (int) $thread->requester_user_id);

        return $item ?? null;
    }

    public function reactions(SupportMessage $message, int $viewer): array
    {
        $rows = $message->reactions()->with('user:id,name')->get();

        return ['reactions' => $rows->groupBy('reaction')->map(fn ($items, $value) => [
            'reaction' => (string) $value, 'count' => $items->count(),
            'reacted' => $items->contains(fn ($row) => (int) $row->user_id === $viewer),
            'users' => $items->map(fn ($row) => (string) $row->user?->name)->values()->all(),
        ])->values()->all(), 'my_reaction' => $rows->first(fn ($row) => (int) $row->user_id === $viewer)?->reaction];
    }
}
