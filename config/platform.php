<?php

return [
    // Platform mode exposes central administration and the audited tenant routes
    // below. Every other operational route remains closed.
    'mode' => env('PLATFORM_MODE', 'legacy'),
    'activity_preview_enabled' => (bool) env('PLATFORM_ACTIVITY_PREVIEW_ENABLED', false),
    'activity_protected_store_ids' => array_filter(array_map('trim', explode(',', (string) env('PLATFORM_ACTIVITY_PROTECTED_STORE_IDS', '')))),
    'activity_preview_store_ids' => array_filter(array_map('trim', explode(',', (string) env('PLATFORM_ACTIVITY_PREVIEW_STORE_IDS', '')))),
    'connection_sample_percent' => (int) env('PLATFORM_CONNECTION_SAMPLE_PERCENT', 1),
    // Enable only after applying the central migration and validating the flow.
    'store_app_requests_enabled' => env('PLATFORM_STORE_APP_REQUESTS_ENABLED', false),
    'storefront_read_enabled' => env('PLATFORM_STOREFRONT_READ_ENABLED', false),
    'storefront_engagement_enabled' => (bool) env('PLATFORM_STOREFRONT_ENGAGEMENT_ENABLED', false),
    'storefront_home_enabled' => env('PLATFORM_STOREFRONT_HOME_ENABLED', false),
    'storefront_notifications_enabled' => env('PLATFORM_STOREFRONT_NOTIFICATIONS_ENABLED', false),
    'storefront_account_enabled' => env('PLATFORM_STOREFRONT_ACCOUNT_ENABLED', false),
    'storefront_information_enabled' => env('PLATFORM_STOREFRONT_INFORMATION_ENABLED', false),
    'storefront_reviews_enabled' => env('PLATFORM_STOREFRONT_REVIEWS_ENABLED', false),
    'storefront_related_enabled' => env('PLATFORM_STOREFRONT_RELATED_ENABLED', false),
    'storefront_auth_enabled' => env('PLATFORM_STOREFRONT_AUTH_ENABLED', false),
    'storefront_wholesale_enabled' => env('PLATFORM_STOREFRONT_WHOLESALE_ENABLED', false),
    'storefront_collections_enabled' => env('PLATFORM_STOREFRONT_COLLECTIONS_ENABLED', false),
    'storefront_orders_enabled' => env('PLATFORM_STOREFRONT_ORDERS_ENABLED', false),
    'storefront_checkout_enabled' => env('PLATFORM_STOREFRONT_CHECKOUT_ENABLED', false),
    'storefront_shipping_enabled' => env('PLATFORM_STOREFRONT_SHIPPING_ENABLED', false),
    'storefront_support_enabled' => env('PLATFORM_STOREFRONT_SUPPORT_ENABLED', false),
    'storefront_images_enabled' => env('PLATFORM_STOREFRONT_IMAGES_ENABLED', false),
    'storefront_video_enabled' => env('PLATFORM_STOREFRONT_VIDEO_ENABLED', false),
    'storefront_startup_enabled' => env('PLATFORM_STOREFRONT_STARTUP_ENABLED', false),
    // Operator-reviewed per-store Android release policy. No global app identity.
    'storefront_android_releases' => json_decode((string) env('PLATFORM_STOREFRONT_ANDROID_RELEASES', '{}'), true),
    'storefront_profile_enabled' => env('PLATFORM_STOREFRONT_PROFILE_ENABLED', false),
    'storefront_recovery_enabled' => env('PLATFORM_STOREFRONT_RECOVERY_ENABLED', false),
    'storefront_coupons_enabled' => env('PLATFORM_STOREFRONT_COUPONS_ENABLED', false),
    'storefront_cancellation_enabled' => env('PLATFORM_STOREFRONT_CANCELLATION_ENABLED', false),
    'storefront_links_enabled' => env('PLATFORM_STOREFRONT_LINKS_ENABLED', false),
    // Explicit Doctor Bike migration binding; never inferred from branding.
    'storefront_legacy_link_store_id' => env('PLATFORM_STOREFRONT_LEGACY_LINK_STORE_ID'),
    'inventory_audit_token' => env('INVENTORY_AUDIT_TOKEN'),
    // Expand this audited compatibility surface only alongside isolation and
    // side-effect tests. Customer APIs, uploads, jobs and integrations stay shut.
    'tenant_routes' => ['POST api/me', 'GET api/app/settings', 'POST api/update/profile',
        'GET api/employee/home/data',
        'POST api/qr-scan', 'GET api/employee/my/attendance/history',
        'POST api/employee/wifi-presence', 'GET api/qr-generation', 'GET api/qr-history',
        'PUT api/app/settings',
        'GET api/admin/ui-preferences', 'PUT api/admin/ui-preferences',
        'GET api/online-store/sales-policy', 'PUT api/online-store/sales-policy',
        'POST api/platform-devices', 'DELETE api/platform-devices',
        'GET api/platform-realtime', 'POST api/platform-realtime/auth',
        ...array_keys(\App\Services\Platform\EmployeeOperationsWorkspace::ROUTES)],
    'tenant_rate_limit' => 120,
];
