<?php

declare(strict_types=1);

// The application and all credentials stay outside every public_html directory.
// No framework, session, queue or database is booted while activation is absent.
$privateRoot = '__PRIVATE_ROOT__';
$release = '__RELEASE_PATH__';
$revision = '__SOURCE_REVISION__';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if (preg_match('~(?:^|/)\.[^/]*(?:/|$)~', $path)
    || preg_match('~^/(?:vendor|app|bootstrap|config|database|resources|routes|storage|artisan|composer\.(?:json|lock))(?:/|$)~i', $path)) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['code' => 'not_found']);
    exit;
}
$activation = @file_get_contents($privateRoot.'/shared/active-release.json');
$settings = is_string($activation) ? json_decode($activation, true) : null;
$active = is_array($settings) && ($settings['schema'] ?? null) === 1
    && ($settings['release'] ?? null) === basename($release)
    && ($settings['revision'] ?? null) === $revision
    && ($settings['domain'] ?? null) === 'retail-platform.dr-bike.shop'
    && is_file($release.'/.env') && is_file($release.'/vendor/autoload.php');
if ($path === '/deployment-health' && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['service' => 'retail-platform', 'revision' => $revision,
        'code_uploaded' => true, 'dependencies_present' => @is_file($release.'/vendor/autoload.php'),
        'application_active' => $active]);
    exit;
}
if (!$active) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Retry-After: 300');
    echo json_encode(['service' => 'retail-platform', 'code' => 'platform_setup_pending']);
    exit;
}
require $release.'/public/index.php';
