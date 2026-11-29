<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Support\AppUpdateSettings;
use App\Support\AttendanceSettings;
use App\Support\SalesDailySettings;
use App\Support\ShiplySettings;
use App\Services\InventoryCostingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AppSettingsController extends Controller
{
    public function show(Request $request)
    {
        try {
            return response()->json([
                'status' => 'success',
                'settings' => $this->readAllSettings(),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('app_settings.show_failed', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    public function update(Request $request)
    {
        if (config('platform.mode') === 'platform') {
            app(\App\Services\Platform\EmployeeAttendanceWorkspace::class)->assertAdmin($request);
            if (array_diff(array_keys($request->all()), ['employee_allowed_wifi_ssids'])) {
                throw \Illuminate\Validation\ValidationException::withMessages(['settings' => 'هذا التعديل غير متاح حاليًا.']);
            }
            $data = $request->validate(['employee_allowed_wifi_ssids' => ['present', 'nullable', 'string', 'max:2000']]);
            $value = $this->normalizeWifiSsidsForStorage((string) ($data['employee_allowed_wifi_ssids'] ?? ''));
            AppSetting::set(AppSetting::KEY_EMPLOYEE_ALLOWED_WIFI_SSIDS, $value);
            return response()->json(['status' => 'success', 'message' => __('messages.settings_updated'),
                'settings' => ['employee_allowed_wifi_ssids' => $value]]);
        }
        try {
            $admin = $request->user();
            if (! $admin || $admin->type !== 'admin') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Unauthorized. Admins only.',
                ], 200);
            }

            $currencies = config('sales_daily.currencies', ['شيكل', 'دولار', 'دينار']);
            $maxFloatRules = [];
            foreach ($currencies as $currency) {
                $maxFloatRules['sales_daily_max_float.'.$currency] = 'sometimes|numeric|min:0|max:999999';
            }

            $data = $request->validate(array_merge([
                'employee_task_subtask_bonus_default' => 'sometimes|integer|min:0|max:9999',
                'admin_fab_options' => 'nullable|string|max:500',
                'employee_allowed_wifi_ssids' => 'nullable|string|max:2000',
                'password_reset_otp_delivery_method' => 'sometimes|string|in:email,admin,sms',
                'sales_daily_variance_alert_threshold' => 'sometimes|numeric|min:0|max:999999',
                'sales_daily_max_float' => 'sometimes|array',
                'admin_pending_closing_prompt_enabled' => 'sometimes|boolean',
                'attendance' => 'sometimes|array',
                'shiply' => 'sometimes|array',
                'app_update' => 'sometimes|array',
                'inventory_costing_method' => 'sometimes|string|in:fifo,moving_average',
            ], $maxFloatRules));

            if ($request->has('employee_task_subtask_bonus_default')) {
                AppSetting::set(
                    AppSetting::KEY_SUBTASK_BONUS_DEFAULT,
                    (int) $data['employee_task_subtask_bonus_default']
                );
            }
            if ($request->has('admin_fab_options')) {
                AppSetting::set(
                    AppSetting::KEY_ADMIN_FAB_OPTIONS,
                    (string) ($data['admin_fab_options'] ?? '')
                );
            }
            if ($request->has('employee_allowed_wifi_ssids')) {
                AppSetting::set(
                    AppSetting::KEY_EMPLOYEE_ALLOWED_WIFI_SSIDS,
                    $this->normalizeWifiSsidsForStorage((string) ($data['employee_allowed_wifi_ssids'] ?? ''))
                );
            }
            if ($request->has('password_reset_otp_delivery_method')) {
                AppSetting::set(
                    AppSetting::KEY_PASSWORD_RESET_OTP_DELIVERY_METHOD,
                    (string) $data['password_reset_otp_delivery_method']
                );
            }
            if ($request->has('sales_daily_variance_alert_threshold')) {
                AppSetting::set(
                    AppSetting::KEY_SALES_DAILY_VARIANCE_ALERT_THRESHOLD,
                    (float) $data['sales_daily_variance_alert_threshold']
                );
            }
            if ($request->has('sales_daily_max_float')) {
                $incoming = $request->input('sales_daily_max_float', []);
                $merged = SalesDailySettings::maxFloatMap();
                if (is_array($incoming)) {
                    foreach ($currencies as $currency) {
                        if (array_key_exists($currency, $incoming)) {
                            $merged[$currency] = max(0, (float) $incoming[$currency]);
                        }
                    }
                }
                AppSetting::set(
                    AppSetting::KEY_SALES_DAILY_MAX_FLOAT_JSON,
                    json_encode($merged, JSON_UNESCAPED_UNICODE)
                );
            }
            if ($request->has('admin_pending_closing_prompt_enabled')) {
                AppSetting::set(
                    AppSetting::KEY_ADMIN_PENDING_CLOSING_PROMPT_ENABLED,
                    $data['admin_pending_closing_prompt_enabled'] ? '1' : '0'
                );
            }
            if ($request->has('attendance') && is_array($request->input('attendance'))) {
                AttendanceSettings::updateFromArray($request->input('attendance'));
            }
            if ($request->has('shiply') && is_array($request->input('shiply'))) {
                ShiplySettings::updateFromArray($request->input('shiply'));
            }
            if ($request->has('app_update') && is_array($request->input('app_update'))) {
                AppUpdateSettings::updateFromArray($request->input('app_update'));
            }
            if ($request->has('inventory_costing_method')) {
                app(InventoryCostingService::class)->setMethod((string) $data['inventory_costing_method']);
            }

            return response()->json([
                'status' => 'success',
                'message' => __('messages.settings_updated'),
                'settings' => $this->readAllSettings(),
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => __('messages.validation_failed'),
                'errors' => $e->errors(),
            ], 200);
        } catch (\Throwable $e) {
            Log::error('app_settings.update_failed', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => __('messages.something_wrong'),
            ], 200);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function readAllSettings(): array
    {
        return [
            'employee_task_subtask_bonus_default' => AppSetting::getInt(
                AppSetting::KEY_SUBTASK_BONUS_DEFAULT,
                5
            ),
            'admin_fab_options' => AppSetting::get(
                AppSetting::KEY_ADMIN_FAB_OPTIONS,
                'newInvoice,newEmployee,newExpense,newCustomer'
            ),
            'employee_allowed_wifi_ssids' => AppSetting::get(
                AppSetting::KEY_EMPLOYEE_ALLOWED_WIFI_SSIDS,
                config('platform.mode') === 'platform' ? '' : implode(',', config('employee_wifi.allowed_ssids', []))
            ),
            'password_reset_otp_delivery_method' => AppSetting::get(
                AppSetting::KEY_PASSWORD_RESET_OTP_DELIVERY_METHOD,
                'email'
            ),
            'sales_daily_variance_alert_threshold' => SalesDailySettings::varianceAlertThreshold(),
            'sales_daily_max_float' => SalesDailySettings::maxFloatMap(),
            'admin_pending_closing_prompt_enabled' => AppSetting::getBool(
                AppSetting::KEY_ADMIN_PENDING_CLOSING_PROMPT_ENABLED,
                true
            ),
            'attendance' => AttendanceSettings::toArray(),
            'shiply' => ShiplySettings::toArray(),
            'app_update' => AppUpdateSettings::all(),
            'inventory_costing_method' => AppSetting::get(
                AppSetting::KEY_INVENTORY_COSTING_METHOD,
                InventoryCostingService::METHOD_FIFO
            ),
            'inventory_costing_method_effective_from' => AppSetting::get(
                AppSetting::KEY_INVENTORY_COSTING_METHOD_EFFECTIVE_FROM,
                null
            ),
        ];
    }

    protected function normalizeWifiSsidsForStorage(string $raw): string
    {
        return collect(preg_split('/[\r\n,]+/', $raw) ?: [])
            ->map(fn ($ssid) => trim((string) $ssid))
            ->filter()
            ->unique()
            ->values()
            ->implode(',');
    }
}
