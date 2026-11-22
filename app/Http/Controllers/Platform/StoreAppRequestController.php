<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Platform\StoreAppEvent;
use App\Models\Platform\StoreAppRequest;
use App\Services\Platform\PlatformApiContext;
use App\Services\Platform\StoreAppRequests;
use App\Services\Platform\StoreIdentity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StoreAppRequestController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(config('platform.store_app_requests_enabled'), 503, 'طلبات تطبيقات المتجر غير متاحة حاليًا.');

            return $next($request);
        });
    }

    public function show(string $store, PlatformApiContext $context)
    {
        app(StoreIdentity::class)->member($context->user, $store, true);

        return response()->json(['app_request' => StoreAppRequest::where('store_id', $store)->first()])->header('Cache-Control', 'no-store');
    }

    public function save(Request $request, string $store, PlatformApiContext $context, StoreAppRequests $service)
    {
        app(StoreIdentity::class)->member($context->user, $store, true);
        $data = $request->validate(['expected_version' => 'required|integer|min:0', 'submit' => 'required|boolean',
            'name' => 'required|string|max:60', 'description' => 'required|string|max:2000',
            'languages' => 'required|array|min:1|max:3', 'languages.*' => 'required|in:ar,en,he|distinct',
            'support_email' => 'required|email|max:255', 'privacy_url' => 'required|url:https|max:500',
            'support_url' => 'required|url:https|max:500']);

        return response()->json(['app_request' => $service->save($context->user, $store, $data)])->header('Cache-Control', 'no-store');
    }

    public function index()
    {
        return view('platform.store-apps', ['rows' => StoreAppRequest::with('store')->latest()->paginate(20)]);
    }

    public function edit(string $id)
    {
        $row = StoreAppRequest::findOrFail($id);

        return view('platform.store-app-review', ['row' => $row, 'next' => StoreAppRequests::NEXT[$row->status] ?? [],
            'events' => StoreAppEvent::where('request_id', $id)->orderBy('version')->get()]);
    }

    public function review(Request $request, string $id, StoreAppRequests $service)
    {
        $data = $request->validate(['expected_version' => 'required|integer|min:1', 'status' => 'required|string|max:32',
            'android_id' => ['nullable', 'string', 'max:180', 'regex:/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){2,}$/D'],
            'ios_id' => ['nullable', 'string', 'max:180', 'regex:/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){2,}$/D'],
            'note' => 'nullable|string|max:1000', 'artifact_sha256' => ['nullable', 'regex:/^[a-f0-9]{64}$/D'],
            'source_commit' => ['nullable', 'regex:/^[a-f0-9]{40}$/D'], 'app_version' => ['nullable', 'regex:/^\d+\.\d+\.\d+$/D'],
            'build_number' => 'nullable|integer|min:1', 'store_url' => 'nullable|url:https|max:500']);
        $data['expected_version'] = (int) $data['expected_version'];
        if (isset($data['build_number'])) {
            $data['build_number'] = (int) $data['build_number'];
        }
        $service->review(Auth::guard('platform')->user(), $id, $data);

        return redirect()->route('platform.store-apps.edit', $id)->with('status', 'تم تسجيل الحالة. لا ينفذ هذا الإجراء بناءً أو رفعًا تلقائيًا.');
    }
}
