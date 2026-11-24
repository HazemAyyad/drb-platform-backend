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
$androidLinks = $path === '/.well-known/assetlinks.json'
    && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
if ((!$androidLinks && preg_match('~(?:^|/)\.[^/]*(?:/|$)~', $path))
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
if ($androidLinks) {
    $raw = @file_get_contents($privateRoot.'/shared/android-app-links.json');
    $links = is_string($raw) ? json_decode($raw, true) : null;
    $expected = ['11111111-1111-4111-8111-111111111111' => 'com.retailplatform.preview.storea',
        '33333333-3333-4333-8333-333333333333' => 'com.retailplatform.preview.altamayoz'];
    $result = [];
    if (is_array($links) && ($links['schema'] ?? null) === 1
        && ($links['domain'] ?? null) === 'retail-platform.dr-bike.shop'
        && is_array($links['applications'] ?? null) && count($links['applications']) === count($expected)) {
        foreach ($links['applications'] as $app) {
            if (!is_array($app)) {
                $result = [];
                break;
            }
            $id = $app['store_id'] ?? '';
            $fingerprints = $app['sha256_cert_fingerprints'] ?? null;
            if (!isset($expected[$id]) || ($app['android_id'] ?? null) !== $expected[$id]
                || !is_array($fingerprints) || count($fingerprints) !== 1
                || !is_string($fingerprints[0]) || !preg_match('/^(?:[0-9A-F]{2}:){31}[0-9A-F]{2}$/D', $fingerprints[0])) {
                $result = [];
                break;
            }
            $result[] = ['relation' => ['delegate_permission/common.handle_all_urls'],
                'target' => ['namespace' => 'android_app', 'package_name' => $expected[$id],
                    'sha256_cert_fingerprints' => $fingerprints]];
            unset($expected[$id]);
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    if ($expected !== [] || count($result) !== 2) {
        http_response_code(404);
        echo json_encode(['code' => 'app_links_not_configured']);
    } else {
        echo json_encode($result, JSON_UNESCAPED_SLASHES);
    }
    exit;
}
require $release.'/public/index.php';
