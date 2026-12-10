<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Platform\AccountRecovery;
use Illuminate\Http\Request;

final class AccountRecoveryController extends Controller
{
    public function request(Request $request, AccountRecovery $service)
    {
        $data = $request->validate(['email' => 'required|email|max:255']);
        $service->request(strtolower(trim($data['email'])), (string) $request->ip());

        return response()->json(['accepted' => true, 'retry_after' => 60]);
    }

    public function reset(Request $request, AccountRecovery $service)
    {
        $data = $request->validate([
            'email' => 'required|email|max:255', 'code' => 'required|string|digits:6',
            'password' => 'required|string|min:12|max:72|confirmed',
        ]);
        if (strlen($data['password']) > 72) {
            throw \Illuminate\Validation\ValidationException::withMessages(['password' => 'كلمة المرور طويلة جدًا.']);
        }
        $service->reset(strtolower(trim($data['email'])), $data['code'], $data['password'], (string) $request->ip());

        return response()->json(['password_reset' => true]);
    }
}
