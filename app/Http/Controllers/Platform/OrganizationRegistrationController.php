<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Platform\OrganizationRegistration;
use App\Services\Platform\StoreActivity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OrganizationRegistrationController extends Controller
{
    public function start(Request $request, OrganizationRegistration $registration)
    {
        $data = $request->validate([
            'organization_name' => 'required|string|max:255',
            'owner_name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:12|max:72|confirmed',
            'preferred_business_type' => ['sometimes', 'string', Rule::in(StoreActivity::TYPES)],
        ]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'كلمة المرور طويلة جدًا.']);
        }
        $data['email'] = strtolower(trim($data['email']));
        $id = $registration->start($data, (string) $request->ip());

        return response()->json(['registration_id' => $id, 'expires_in' => 900], 202);
    }

    public function verify(Request $request, OrganizationRegistration $registration)
    {
        $data = $request->validate(['registration_id' => 'required|uuid', 'code' => 'required|string|digits:6']);
        $registration->verify(strtolower($data['registration_id']), $data['code'], (string) $request->ip());

        return response()->json(['registered' => true], 201);
    }

    public function resend(Request $request, OrganizationRegistration $registration)
    {
        $data = $request->validate(['registration_id' => 'required|uuid']);
        $registration->resend(strtolower($data['registration_id']), (string) $request->ip());

        return response()->json(['requested' => true, 'resend_after' => 60], 202);
    }
}
