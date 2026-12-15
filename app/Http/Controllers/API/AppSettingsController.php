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
    public const PLATFORM_EDITABLE_FIELDS = ['employee_allowed_wifi_ssids', 'employee_task_subtask_bonus_default', 'admin_fab_options',
        'password_reset_otp_delivery_method', 'sales_daily_variance_alert_threshold', 'sales_daily_max_float',
        'admin_pending_closing_prompt_enabled', 'attendance', 'inventory_costing_method'];
    public function show(Request $request)
    {
        try {
            return response()->json([
                'status' => 'success',
                'settings' => config('platform.mode') === 'platform'
                    ? AppSetting::snapshot(fn () => $this->readAllSettings())
                    : $this->readAllSettings(),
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
            if (array_diff(array_keys($request->all()), self::PLATFORM_EDITABLE_FIELDS)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['settings' => 'هذا الإعداد غير متاح للتعديل من حساب المحل.']);
            }
            if ($request->has('password_reset_otp_delivery_method') && $request->input('password_reset_otp_delivery_method') !== 'admin'
                && $request->input('password_reset_otp_delivery_method') !== AppSetting::get(AppSetting::KEY_PASSWORD_RESET_OTP_DELIVERY_METHOD, 'email')) {
                throw \Illuminate\Validation\ValidationException::withMessages(['password_reset_otp_delivery_method' => 'خدمة الإرسال لم تُفعّل لهذا المحل بعد.']);
            }
            if ($request->has('attendance')) {
                $attendance = $request->input('attendance');
                $current = AttendanceSettings::toArray();
                if (!is_array($attendance)) throw \Illuminate\Validation\ValidationException::withMessages(['attendance' => 'إعدادات الحضور غير صالحة.']);
                $editable = ['attendance_qr_enabled', 'fingerprint_deduplicate_minutes', 'fingerprint_reverse_checkout_window_minutes',
                    'attendance_after_midnight_grace_hour', 'overtime_grace_minutes', 'overtime_grace_effective_from'];
                foreach ($attendance as $key => $value) {
                    if (!in_array($key, $editable, true) && ($key === 'fingerprint_push_token' ? !in_array($value, ['', null], true) : !array_key_exists($key, $current) || $value !== $current[$key])) {
                        throw \Illuminate\Validation\ValidationException::withMessages(['attendance.'.$key => 'ربط جهاز البصمة يُدار من إعدادات المنصة.']);
                    }
                }
                $request->merge(['attendance' => array_replace($current, array_intersect_key($attendance, array_flip($editable)))]);
            }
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
            'attendance' => $this->attendancePayload(),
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

    private function attendancePayload(): array
    {
        $settings = AttendanceSettings::toArray();
        if (config('platform.mode') === 'platform') $settings['fingerprint_push_token'] = '';

        return $settings;
    }
}
