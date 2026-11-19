<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\ImpersonationService as EmployeeImpersonationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AdminImpersonationController extends Controller
{
    public function __construct(
        private readonly EmployeeImpersonationService $impersonationService
    ) {}

    /**
     * Issue an employee session token for admin support / preview (no password).
     */
    public function impersonate(Request $request, int $employeeId)
    {
        try {
            $admin = $request->user();
            if (! $admin || $admin->type !== 'admin') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized. Admins only.',
                ], 200);
            }

            $result = $this->impersonationService->impersonateEmployee($admin, $employeeId);

            return response()->json($result, 200);
        } catch (\Throwable $e) {
            Log::error('impersonate failed', [
                'employee_id' => $employeeId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }
}
