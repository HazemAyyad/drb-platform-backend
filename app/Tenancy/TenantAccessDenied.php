<?php

namespace App\Tenancy;

use Illuminate\Http\Exceptions\HttpResponseException;

final class TenantAccessDenied extends HttpResponseException
{
    public function __construct(string $code, int $status = 403)
    {
        parent::__construct(response()->json(['status' => 'error', 'code' => $code,
            'message' => 'تعذر تنفيذ الطلب ضمن سياق المحل.'], $status));
    }
}
