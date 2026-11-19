<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\OnlineStore\OnlineStoreSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class TenantBaselineSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call(TenantPermissionSeeder::class);

            foreach ([
                'employee_task_subtask_bonus_default' => '5',
                'employee_allowed_wifi_ssids' => '',
                'password_reset_otp_delivery_method' => 'email',
            ] as $key => $value) {
                AppSetting::query()->firstOrCreate(['key' => $key], ['value' => $value]);
            }

            if (! OnlineStoreSettings::query()->find(OnlineStoreSettings::SINGLETON_ID)) {
                $settings = new OnlineStoreSettings;
                $settings->forceFill([
                    'id' => OnlineStoreSettings::SINGLETON_ID,
                    'store_enabled' => false,
                    'maintenance_mode' => false,
                    'checkout_enabled' => false,
                    'cod_enabled' => false,
                    'guest_browsing_enabled' => true,
                    'minimum_order' => 0,
                    'enabled_languages' => ['ar'],
                    'out_of_stock_behavior' => OnlineStoreSettings::OUT_OF_STOCK_BEHAVIOR,
                    'low_stock_threshold' => 0,
                ])->save();
            }
        });
        // No users, products, business transactions, demo catalog, contacts or
        // integration identities are created. The owner is supplied separately.
    }
}
