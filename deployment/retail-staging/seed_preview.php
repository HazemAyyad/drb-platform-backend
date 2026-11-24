<?php

declare(strict_types=1);

use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Models\Seller;
use App\Models\User;
use App\Models\OnlineStore\OnlineStoreAccountLink;
use App\Services\OnlineStore\StoreCustomerOnboardingService;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Operations\TenantFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

stagingAssert(isset($claim, $input) && app()->runningInConsole()
    && config('platform.mode') === 'platform', 'operator_context_required');
foreach (STAGING_STORES as $role => $details) {
    $store = Store::findOrFail($details['id']);
    stagingAssert($store->status === 'active' && $store->database_name === STAGING_DATABASES[$role], 'preview_store_not_ready');
    app(TenantExecution::class)->run($store, function ($connection) use ($store, $role, $details, $input): void {
        stagingAssert($connection->getDatabaseName() === STAGING_DATABASES[$role], 'preview_connection_mismatch');
        $marker = DB::table('app_settings')->where('key', 'staging_preview_seed_version')->value('value');
        if ($marker !== null) {
            stagingAssert($marker === '1' && DB::table('products')->where('model', 'DEMO')->whereBetween('product_code', ['900001', '900005'])->count() === 5
                && DB::table('online_store_listings')->count() === 5, 'existing_preview_seed_mismatch');
            stagingReport(['step' => 'catalog', 'role' => $role, 'complete' => true, 'already_seeded' => true]);

            return;
        }
        stagingAssert(DB::table('products')->count() === 0 && DB::table('online_store_listings')->count() === 0
            && DB::table('online_store_categories')->count() === 0 && DB::table('users')->count() === 1,
            'preview_seed_requires_unused_tenant');
        $root = app(TenantFiles::class)->namespace($store->id);
        if (! is_dir($root.'/public')) {
            stagingAssert(mkdir($root.'/public', 0700), 'preview_media_directory_failed');
        }
        $now = now();
        DB::transaction(function () use ($store, $role, $details, $input, $root, $now): void {
            $category = DB::table('online_store_categories')->insertGetId(['name_translations' => json_encode(['ar' => 'منتجات تجريبية', 'en' => 'Demo products']),
                'is_active' => true, 'show_on_home' => true, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now]);
            $labels = ['حد أدنى 5 — جملة من 10 للجميع', 'جملة من 10 للحساب المعتمد', 'تجزئة فقط', 'جملة فقط للحساب المعتمد', 'جملة فقط من 10 للجميع'];
            foreach ($labels as $offset => $label) {
                $number = $offset + 1;
                $retail = ($role === 'doctor_bike_preview' ? 100 : 120) + $offset * 20;
                $id = DB::table('products')->insertGetId(['id' => $number, 'nameAr' => 'عينة تجريبية '.$number.' — '.$label,
                    'nameEng' => 'Synthetic demo product '.$number, 'nameAbree' => 'מוצר לדוגמה '.$number,
                    'descriptionAr' => 'بيانات مصطنعة للفحص فقط؛ هذا المنتج غير معروض للبيع الحقيقي.',
                    'descriptionEng' => 'Synthetic QA data only. No real sale or fulfillment.',
                    'normailPrice' => $retail, 'wholesalePrice' => $retail - 20, 'stock' => 250,
                    'product_code' => (string) (900000 + $number), 'isShow' => true,
                    'is_sale_blocked' => false, 'isNewItem' => true, 'isMoreSales' => false,
                    'model' => 'DEMO', 'manufactureYear' => 2026, 'discount' => 0,
                    'created_at' => $now, 'updated_at' => $now]);
                $listing = DB::table('online_store_listings')->insertGetId(['product_id' => $id, 'status' => 'published',
                    'readiness_state' => 'complete', 'is_new' => true, 'is_featured' => $number <= 2,
                    'show_on_home' => true, 'sort_order' => $number, 'published_at' => $now,
                    'minimum_sale_quantity' => in_array($number, [1, 4, 5], true) ? 5 : 1,
                    'retail_enabled' => $number <= 3, 'wholesale_enabled' => $number !== 3,
                    'wholesale_min_quantity' => in_array($number, [1, 2, 5], true) ? 10 : null,
                    'wholesale_eligibility' => in_array($number, [1, 5], true) ? 'everyone' : 'approved_accounts',
                    'created_at' => $now, 'updated_at' => $now]);
                DB::table('online_store_category_listing')->insert(['online_store_listing_id' => $listing,
                    'online_store_category_id' => $category, 'sort_order' => $number, 'created_at' => $now, 'updated_at' => $now]);
                // Code-generated DEMO placeholder, not a photo or imported shop asset.
                $image = imagecreatetruecolor(480, 480);
                imagefill($image, 0, 0, imagecolorallocate($image, 244, 245, 248));
                $ink = imagecolorallocate($image, 35, 49, 80);
                imagerectangle($image, 70, 80, 410, 330, $ink);
                imagestring($image, 5, 180, 190, 'DEMO '.$number, $ink);
                imagestring($image, 4, 130, 365, strtoupper($details['slug']).' PREVIEW', $ink);
                ob_start();
                imagepng($image);
                $bytes = ob_get_clean();
                imagedestroy($image);
                $filename = 'preview-product-'.$number.'.png';
                $path = app(TenantFiles::class)->path('public/'.$filename);
                if (is_file($path)) {
                    stagingAssert(hash_equals(hash('sha256', $bytes), hash_file('sha256', $path)), 'existing_preview_image_mismatch');
                } else {
                    stagingNew($path, $bytes);
                }
                DB::table('online_store_media_presentations')->insert(['online_store_listing_id' => $listing,
                    'source_type' => 'store_specific', 'store_media_path' => 'tenants/'.$store->id.'/public/'.$filename,
                    'media_metadata' => json_encode(['media_type' => 'image', 'synthetic' => true]),
                    'is_main' => true, 'is_visible' => true, 'sort_order' => 0, 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach (['retail', 'dual', 'wholesale'] as $offset => $accountRole) {
                $account = $input['access']['customers'][$role][$accountRole] ?? [];
                stagingAssert(($account['email'] ?? null) === $accountRole.'@'.$details['slug'].'.preview.example.invalid'
                    && is_string($account['password'] ?? null) && strlen($account['password']) >= 24, 'invalid_preview_customer');
                $user = new User;
                $user->forceFill(['name' => 'زبون تجريبي '.$accountRole, 'email' => $account['email'],
                    'password' => Hash::make($account['password']), 'phone' => '+97059900010'.$offset,
                    'type' => 'User', 'is_blocked' => false])->save();
                if ($accountRole !== 'wholesale') {
                    app(StoreCustomerOnboardingService::class)->ensureCustomerAccount($user);
                }
                if ($accountRole !== 'retail') {
                    $seller = Seller::create(['name' => 'حساب جملة تجريبي '.$accountRole, 'phone' => $user->phone,
                        'type' => 'seller', 'is_canceled' => false, 'notes' => 'Synthetic staging identity only.']);
                    $link = new OnlineStoreAccountLink;
                    $link->forceFill(['user_id' => $user->id, 'role' => 'seller', 'seller_id' => $seller->id,
                        'customer_id' => null, 'account_source' => 'admin_app', 'status' => 'active',
                        'linked_by' => 1, 'verified_by' => 1, 'verified_at' => $now])->save();
                }
            }
            DB::table('online_store_settings')->where('id', 1)->update(['store_enabled' => true, 'maintenance_mode' => false,
                'checkout_enabled' => true, 'cod_enabled' => true, 'guest_browsing_enabled' => true, 'sales_mode' => 'both',
                'enabled_languages' => json_encode(['ar', 'en', 'he']),
                'cancellation_policy_translations' => json_encode(['ar' => 'الإلغاء متاح قبل التسليم وفق حالة الطلب. بيانات تجريبية فقط.']),
                'terms_translations' => json_encode(['ar' => 'متجر تجريبي: جميع المنتجات والأسعار والطلبات مصطنعة للفحص.']),
                'updated_at' => $now]);
            foreach (['shiply_enabled' => '0', 'shiply_mode' => 'test', 'staging_preview_seed_version' => '1'] as $key => $value) {
                DB::table('app_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'created_at' => $now, 'updated_at' => $now]);
            }
        });
        if ($role === 'altamayoz_preview') {
            StoreBranding::where('store_id', $store->id)->update(['primary_color' => '#005EA8', 'secondary_color' => '#071D42']);
        }
        stagingReport(['step' => 'catalog', 'role' => $role, 'complete' => true, 'synthetic_products' => 5, 'synthetic_customers' => 3]);
    });
}
