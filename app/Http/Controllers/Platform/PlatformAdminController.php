<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Platform\Organization;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\Store;
use App\Models\Platform\Subscription;

class PlatformAdminController extends Controller
{
    public function dashboard()
    {
        return view('platform.dashboard', ['counts' => [
            'organizations' => Organization::count(), 'stores' => Store::count(),
            'plans' => Plan::count(), 'subscriptions' => Subscription::count(),
        ], 'recent' => PlatformAuditLog::query()->latest()->limit(8)->get()]);
    }

    public function audit()
    {
        return view('platform.audit', ['logs' => PlatformAuditLog::query()->with('actor')->latest()->paginate(25)]);
    }
}
