<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\PlatformAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AppUpdateController
{
    private const SYSTEMS = ['android' => 'Android', 'ios' => 'iOS', 'windows' => 'Windows'];
    private const VERSION = 'regex:/^\d{1,9}\.\d{1,9}\.\d{1,9}$/D';

    private function updates()
    {
        return DB::connection('platform')->table('platform_app_updates');
    }

    public function index()
    {
        return view('platform.app-updates', [
            'systems' => self::SYSTEMS,
            'updates' => $this->updates()->get()->keyBy('platform'),
        ]);
    }

    public function save(Request $request, string $platform, PlatformAudit $audit)
    {
        $data = $request->validate([
            'mode' => 'required|in:off,optional,required',
            'latest_version' => ['required', self::VERSION],
            'latest_build' => 'required|integer|min:1|max:2147483647',
            'minimum_version' => ['present', 'nullable', self::VERSION],
            'minimum_build' => 'required|integer|min:0|max:2147483647',
            'url' => ['required', 'url:https', 'max:2048', 'regex:/^https:\/\/[^@\s\/]+(?:\/[^\s]*)?$/iD'],
            'title' => 'required|string|max:100',
            'message' => 'required|string|max:1000',
        ], [
            'url.*' => 'أدخل رابط تحميل صالحًا يبدأ بـ https://',
            '*.regex' => 'اكتب رقم الإصدار بصيغة 1.0.2',
            '*.required' => 'أكمل الحقول المطلوبة.',
            '*.integer' => 'أدخل رقم بناء صحيحًا.',
        ]);
        if ($data['minimum_version'] !== null && !$data['minimum_build']) {
            throw ValidationException::withMessages(['minimum_build' => 'حدّد رقم بناء للحد الأدنى.']);
        }
        if ($data['minimum_build'] && $this->older($data['latest_version'], $data['latest_build'],
            $data['minimum_version'] ?? $data['latest_version'], $data['minimum_build'])) {
            throw ValidationException::withMessages(['minimum_build' => 'الحد الأدنى يتجاوز آخر إصدار متاح.']);
        }
        if ($data['mode'] === 'required' || ($data['mode'] === 'optional' && $data['minimum_build'])) {
            $request->validate(['confirmed' => 'accepted'], ['confirmed.accepted' => 'أكّد توفر النسخة للجميع قبل فرض التحديث.']);
        }

        DB::connection('platform')->transaction(function () use ($platform, $data, $audit) {
            $before = $this->updates()->where('platform', $platform)->lockForUpdate()->first();
            $this->updates()->updateOrInsert(['platform' => $platform], $data + [
                'updated_at' => now(), 'created_at' => $before->created_at ?? now(),
            ]);
            $audit->record('drb.update.'.$platform, null, $before ? (array) $before : null, $data);
        });

        return redirect()->route('platform.app-updates')->with('status', 'تم حفظ إعدادات '.self::SYSTEMS[$platform]);
    }

    // TestFlight build numbers can restart with each marketing version.
    private function older(string $version, int $build, string $target, int $targetBuild): bool
    {
        $comparison = version_compare($version, $target);

        return $comparison < 0 || ($comparison === 0 && $build < $targetBuild);
    }

    public function check(Request $request)
    {
        $input = $request->validate([
            'platform' => 'required|in:android,ios,windows',
            'current_version' => ['required', self::VERSION],
            'current_build' => 'required|integer|min:0|max:2147483647',
        ]);
        $row = $this->updates()->where('platform', $input['platform'])->first();
        $behind = fn ($version, $build) => $this->older($input['current_version'], $input['current_build'], $version, $build);
        $available = $row && $row->mode !== 'off' && $behind($row->latest_version, $row->latest_build);
        $result = ['status' => 'success', 'has_update' => $available, 'force_update' => false];
        if ($available) {
            $result['force_update'] = $row->mode === 'required' || ($row->minimum_build &&
                $behind($row->minimum_version ?? $row->latest_version, $row->minimum_build));
            $result += array_intersect_key((array) $row, array_flip(['latest_version', 'latest_build', 'url', 'title', 'message']));
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function seen(Request $request, \App\Services\Platform\PlatformApiContext $context)
    {
        abort_unless($context->user && $context->session, 401);
        $data = $request->validate([
            'store_id' => 'required|uuid',
            'installation' => 'required|uuid',
            'platform' => 'required|in:android,ios,windows',
            'version' => ['required', self::VERSION],
            'build' => 'required|integer|min:0|max:2147483647',
        ]);
        $db = DB::connection('platform');
        $granted = $db->table('platform_personal_access_tokens')
            ->where('platform_session_id', $context->session->id)
            ->where('platform_user_id', $context->user->id)
            ->where('store_id', $data['store_id'])
            ->whereNull('support_session_id')->where('expires_at', '>', now())->exists();
        abort_unless($granted, 403);
        $db->table('platform_app_versions')->upsert(
            [$data + ['platform_user_id' => $context->user->id, 'last_seen_at' => now()]],
            ['store_id', 'platform_user_id', 'installation'],
            ['version', 'platform', 'build', 'last_seen_at']
        );

        return response()->json(['status' => 'success']);
    }

    public function report(Request $request)
    {
        $filter = $request->validate(['store' => 'nullable|uuid', 'platform' => 'nullable|in:android,ios,windows']);
        $db = DB::connection('platform');
        $versions = $db->table('platform_app_versions as v')
            ->when($filter['store'] ?? null, fn ($q, $store) => $q->where('v.store_id', $store))
            ->when($filter['platform'] ?? null, fn ($q, $os) => $q->where('v.platform', $os));

        return view('platform.app-versions', [
            'systems' => self::SYSTEMS,
            'stores' => $db->table('stores')->orderBy('name')->get(['id', 'name']),
            'summary' => (clone $versions)->selectRaw('platform, version, build, COUNT(DISTINCT installation) as devices, COUNT(DISTINCT platform_user_id) as accounts')
                ->groupBy('platform', 'version', 'build')->orderBy('platform')->orderByDesc('devices')->get(),
            'rows' => $versions->join('stores as s', 's.id', '=', 'v.store_id')
                ->join('platform_users as u', 'u.id', '=', 'v.platform_user_id')
                ->select('s.name as shop', 'u.name as account', 'v.platform', 'v.version', 'v.build', 'v.last_seen_at')
                ->orderByDesc('last_seen_at')->orderBy('v.store_id')->orderBy('v.platform_user_id')->orderBy('v.installation')
                ->paginate(30)->withQueryString(),
        ]);
    }
}
