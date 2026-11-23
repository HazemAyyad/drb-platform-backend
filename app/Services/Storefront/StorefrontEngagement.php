<?php

namespace App\Services\Storefront;

use App\Http\Controllers\Platform\PublicStoreController;
use App\Models\OnlineStore\OnlineStorePopupCampaign;
use App\Models\Platform\Store;
use App\Models\Store\StoreUser;
use App\Services\OnlineStore\BannerService;
use App\Services\OnlineStore\PopupCampaignService;
use App\Services\OnlineStore\StoreCatalogQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Read eligibility separately; only an explicit bounded event mutates analytics. */
final class StorefrontEngagement
{
    public function __construct(private readonly PopupCampaignService $popups) {}

    private function identity(Request $request, Store $store, ?StoreUser $user): array
    {
        foreach (['X-Store-Visitor-ID', 'X-Store-Session-ID'] as $header) {
            abort_unless(is_string($request->header($header)) && Str::isUuid($request->header($header)), 422);
        }

        return ['visitor' => hash('sha256', $store->id.'|'.strtolower($request->header('X-Store-Visitor-ID'))),
            'session' => hash('sha256', $store->id.'|'.strtolower($request->header('X-Store-Session-ID'))),
            'role' => app(CustomerAccountContext::class)->audienceRole(), 'actor' => (int) ($user?->id ?? 0)];
    }

    public function read(Request $request, Store $store, ?StoreUser $user): array
    {
        $identity = $this->identity($request, $store, $user);
        $campaign = $this->popups->eligible($request, $user);
        $popup = $campaign ? $this->popups->storefrontPayload($campaign) : null;
        if ($popup) {
            $popup['image_path'] = app(PublicStoreProduct::class)->mediaPath($popup['image_path'], $store);
            foreach (['title_translations', 'content_translations', 'button_translations'] as $field) {
                $popup[$field] = (object) array_filter(array_intersect_key((array) $popup[$field], array_flip(['ar', 'en', 'he'])), fn ($text) => is_string($text) && mb_strlen($text) <= 20000);
            }
            // Promotions keep their whole filtered destination, including global campaigns.
            if ($campaign->action_type === 'promotion') {
                $popup['action_type'] = 'promotion';
                $popup['action_target_id'] = (int) $campaign->action_target_id;
                $popup['action_product_id'] = null;
            }
            if ($popup['action_type'] === 'url' && ! self::safeUrl($popup['action_url'])) {
                $popup['action_type'] = 'none';
                $popup['action_url'] = null;
            }
        }
        $home = app(PublicStoreController::class)->homePayload($store, app(StoreCatalogQuery::class), app(CustomerAccountContext::class)->priceContext());
        $sections = collect($home['sections'])->filter(fn ($section) => $section['section_type'] === 'maintenance' || count($section['items']) > 0)->pluck('id')->all();
        // Virtual first-run sections have no administrative counter row.
        $sections = DB::table('online_store_home_sections')->whereIn('id', $sections)->where('is_visible', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $banners = collect($home['sections'])->flatMap(fn ($section) => $section['section_type'] === 'hero' ? $section['items'] : [])->pluck('id')->all();
        $receipt = ['schema' => 1, 'store' => $store->id, ...$identity, 'expires' => now()->addMinutes(15)->timestamp,
            'campaign' => $campaign ? (int) $campaign->id : null, 'sections' => $sections, 'banners' => $banners];

        return ['popup_campaign' => $popup, 'section_ids' => $sections, 'event_receipt' => Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR))];
    }

    public function record(Request $request, Store $store, ?StoreUser $user, array $data): array
    {
        $identity = $this->identity($request, $store, $user);
        try {
            $receipt = json_decode(Crypt::decryptString($data['event_receipt']), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            abort(422);
        }
        abort_unless(is_array($receipt) && ($receipt['schema'] ?? null) === 1 && ($receipt['store'] ?? null) === $store->id
            && ($receipt['visitor'] ?? null) === $identity['visitor'] && ($receipt['session'] ?? null) === $identity['session']
            && ($receipt['actor'] ?? null) === $identity['actor'] && ($receipt['role'] ?? null) === $identity['role'], 403);
        $actorHash = hash('sha256', $identity['actor'].'|'.$identity['visitor']);
        $requestId = strtolower($data['client_request_id']);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = DB::table('online_store_engagement_receipts')->where('store_uuid', $store->id)->where('actor_hash', $actorHash)->where('client_request_id', $requestId)->first();
        if ($existing) {
            abort_unless(hash_equals($existing->fingerprint, $fingerprint), 409);

            return ['client_request_id' => $requestId, 'recorded' => true, 'replayed' => true];
        }
        abort_unless(is_int($receipt['expires'] ?? null) && $receipt['expires'] >= now()->timestamp, 409);
        abort_if(DB::table('online_store_engagement_receipts')->where('store_uuid', $store->id)->where('visitor_hash', $identity['visitor'])->where('created_at', '>=', now()->subMinute())->count() >= 30, 429);
        $event = $data['event_type'];
        $target = $data['target_id'] ?? null;
        if ($event === 'home_view') {
            abort_if($target !== null || array_diff($data['section_ids'] ?? [], $receipt['sections']), 422);
            DB::table('online_store_home_sections')->whereIn('id', $data['section_ids'] ?? [])->where('is_visible', true)->increment('view_count');
        } elseif ($event === 'banner_click') {
            abort_if(! $target || isset($data['section_ids']) || ! in_array($target, $receipt['banners'], true), 422);
            abort_unless(app(BannerService::class)->active()->contains('id', $target), 409);
            DB::table('online_store_banners')->where('id', $target)->increment('click_count');
        } else {
            abort_if(! $target || isset($data['section_ids']) || $target !== $receipt['campaign'], 422);
            $campaign = OnlineStorePopupCampaign::query()->find($target);
            abort_unless($campaign && $this->popups->acceptsEvent($campaign, $user), 409);
            $this->popups->record($campaign, $request, $user, $event);
        }
        DB::table('online_store_engagement_receipts')->insert(['id' => (string) Str::uuid(), 'store_uuid' => $store->id,
            'actor_hash' => $actorHash, 'visitor_hash' => $identity['visitor'], 'client_request_id' => $requestId,
            'fingerprint' => $fingerprint, 'event_type' => $event, 'target_id' => $target, 'created_at' => now()]);

        return ['client_request_id' => $requestId, 'recorded' => true, 'replayed' => false];
    }

    public static function safeUrl(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) && parse_url($value, PHP_URL_SCHEME) === 'https'
            && parse_url($value, PHP_URL_USER) === null && parse_url($value, PHP_URL_PASS) === null;
    }
}
