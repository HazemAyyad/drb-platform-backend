<?php

return [
    'enabled' => (bool) env('PLATFORM_ACCOUNT_MAIL_ENABLED', false),
    'host' => env('PLATFORM_ACCOUNT_MAIL_HOST', 'smtp.hostinger.com'),
    'port' => (int) env('PLATFORM_ACCOUNT_MAIL_PORT', 465),
    'username' => env('PLATFORM_ACCOUNT_MAIL_USERNAME', ''),
    'from_name' => env('PLATFORM_ACCOUNT_MAIL_FROM_NAME', 'DR Bike Platform'),
    'password_file' => env('PLATFORM_ACCOUNT_MAIL_PASSWORD_FILE', ''),
    'organization_signup_plan_code' => env('PLATFORM_ORGANIZATION_SIGNUP_PLAN_CODE', ''),
];
