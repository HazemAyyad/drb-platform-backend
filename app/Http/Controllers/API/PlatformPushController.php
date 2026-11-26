<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class PlatformPushController extends Controller
{
    public function handle(Request $request)
    {
        abort_unless(config('platform_runtime.enabled'), 503);
        app(TaskRuns::class)->configured();
        $context = app(TenantContext::class);
        abort_unless($context->active() && $context->support() === null, 403);
        $rules = ['installation_id' => 'required|uuid'];
        if (! $request->isMethod('delete')) {
            $rules += ['application_id' => 'required|string|max:180',
                'platform' => 'required|in:android,ios', 'token' => 'required|string|min:20|max:4096'];
        }
        $data = $request->validate($rules);
        $actor = $context->membership()->platform_user_id;
        if ($request->isMethod('delete')) {
            app(PushRegistry::class)->revoke($context->store()->id, 'admin', $actor, $data['installation_id']);
            $id = null;
        } else {
            try {
                $id = app(PushRegistry::class)->register($context->store()->id, 'admin', $actor, $context->token()->id, $data);
            } catch (OperationFailed) {
                throw new TenantAccessDenied('push_registration_unavailable', 409);
            }
        }

        return response()->json(['store_id' => $context->store()->id, 'device_id' => $id, 'revoked' => $request->isMethod('delete')])
            ->header('X-Store-ID', $context->store()->id)->header('Cache-Control', 'no-store');
    }
}
