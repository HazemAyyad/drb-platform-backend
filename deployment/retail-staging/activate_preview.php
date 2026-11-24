<?php

declare(strict_types=1);

use App\Models\Platform\Store;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

stagingAssert(isset($claim, $input, $release, $savedRelease) && app()->runningInConsole()
    && config('platform.mode') === 'platform', 'operator_context_required');
// Private diagnostics keep only exception type and numeric driver code. The
// normal public API still exposes no connection details or exception messages.
app()->bind('db.connector.mysql', static fn () => new class extends Illuminate\Database\Connectors\MySqlConnector
{
    public function connect(array $config)
    {
        try {
            return parent::connect($config);
        } catch (Throwable $error) {
            $reason = 'unclassified';
            foreach (['resource temporarily unavailable', 'connection refused', 'no such file or directory',
                'permission denied', 'too many open files', 'connection timed out'] as $known) {
                if (str_contains(strtolower($error->getMessage()), $known)) {
                    $reason = str_replace(' ', '_', $known);
                }
            }
            $diagnostic = $error->getMessage();
            foreach (['password', 'username', 'database', 'host'] as $field) {
                if (is_string($config[$field] ?? null) && $config[$field] !== '') {
                    $diagnostic = str_replace($config[$field], '[redacted]', $diagnostic);
                }
            }
            stagingReport(['step' => 'activate', 'check' => 'mysql_connection_diagnostic',
                'type' => get_class($error), 'vendor_code' => $error instanceof PDOException ? ($error->errorInfo[1] ?? null) : null,
                'sqlstate' => (string) $error->getCode(), 'reason' => $reason,
                'redacted_connection_error' => substr($diagnostic, 0, 250)]);
            throw $error;
        }
    }
});

function previewRequest(string $label, string $method, string $path, array $store, array $body = [], ?string $token = null,
    int $expected = 200, ?string $accountRole = null): array
{
    $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        'HTTP_X_STORE_ID' => $store['id'], 'REMOTE_ADDR' => '198.19.0.20', 'HTTPS' => 'on', 'HTTP_HOST' => STAGING_DOMAIN];
    if ($token !== null) {
        $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
    }
    if ($accountRole !== null) {
        $server['HTTP_X_STORE_ACCOUNT_ROLE'] = $accountRole;
    }
    $request = Request::create('https://'.STAGING_DOMAIN.$path, $method, [], [], [], $server,
        $body === [] ? null : json_encode($body, JSON_THROW_ON_ERROR));
    $kernel = app(Kernel::class);
    $response = $kernel->handle($request);
    $data = json_decode((string) $response->getContent(), true);
    $kernel->terminate($request, $response);
    // This CLI harness runs many HTTP requests in one process. Release request
    // scope/cycles between calls, as a normal PHP-FPM request lifecycle does.
    app()->forgetScopedInstances();
    gc_collect_cycles();
    stagingReport(['step' => 'activate', 'check' => $label, 'status' => $response->getStatusCode(),
        'passed' => $response->getStatusCode() === $expected,
        'code' => is_string($data['code'] ?? null) && preg_match('/^[a-z_]{1,80}$/D', $data['code']) ? $data['code'] : null]);
    stagingAssert($response->getStatusCode() === $expected, 'smoke_'.$label.'_status_'.$response->getStatusCode());
    stagingAssert(is_array($data), 'smoke_invalid_json');

    return $data;
}

$tokens = [];
foreach (STAGING_STORES as $role => $details) {
    $store = Store::findOrFail($details['id']);
    app(TenantExecution::class)->run($store, static function ($connection) use ($store, $role): void {
        stagingAssert($connection->getDatabaseName() === STAGING_DATABASES[$role]
            && DB::table('migrations')->count() === count(glob(database_path('migrations/*.php')))
            && DB::table('app_settings')->where('key', 'staging_preview_seed_version')->value('value') === '1'
            && DB::table('online_store_settings')->where('id', 1)->where('store_enabled', true)->where('checkout_enabled', true)->exists(),
            'preview_not_ready_for_activation');
    });
    $prefix = '/api/platform/public/stores/'.$details['slug'].'/';
    foreach (['startup', 'bootstrap', 'catalog', 'categories', 'home', 'information', 'products/1'] as $endpoint) {
        $body = previewRequest($details['slug'].'_'.str_replace('/', '_', $endpoint), 'GET', $prefix.$endpoint, $details);
        stagingAssert(($body['store']['id'] ?? null) === $store->id, 'smoke_store_identity_mismatch');
    }
    $customerPrefix = '/api/platform/customer/stores/'.$details['slug'].'/';
    $login = previewRequest('retail_login', 'POST', $customerPrefix.'login', $details,
        $input['access']['customers'][$role]['retail']);
    $token = $login['token'] ?? '';
    stagingAssert(is_string($token) && str_starts_with($token, 'rsc_'.$store->id.'.'), 'smoke_session_identity_mismatch');
    $tokens[$role] = $token;
    previewRequest('retail_me', 'GET', $customerPrefix.'me', $details, token: $token);
    $options = previewRequest('checkout_options', 'GET', $customerPrefix.'checkout/options', $details, token: $token);
    $city = $options['cities'][0]['id'] ?? null;
    stagingAssert(is_int($city), 'smoke_delivery_city_missing');
    $address = ['city_id' => $city, 'address' => 'Synthetic staging QA street 12'];
    $cart = previewRequest('cart_below_minimum', 'PUT', $customerPrefix.'cart', $details,
        ['listing_id' => 1, 'quantity' => 4], $token);
    stagingAssert(($cart['totals']['all_lines_available'] ?? null) === false, 'smoke_minimum_not_enforced');
    previewRequest('quote_below_minimum', 'POST', $customerPrefix.'checkout/quote', $details, $address, $token, 422);
    $basePrice = $role === 'doctor_bike_preview' ? 100 : 120;
    foreach ([5, 6, 10, 11] as $quantity) {
        $cart = previewRequest('cart_quantity_'.$quantity, 'PUT', $customerPrefix.'cart', $details,
            ['listing_id' => 1, 'quantity' => $quantity], $token);
        stagingAssert(($cart['totals']['all_lines_available'] ?? null) === true, 'smoke_valid_quantity_rejected');
        $quote = previewRequest('quote_quantity_'.$quantity, 'POST', $customerPrefix.'checkout/quote', $details, $address, $token);
        $unit = $quantity >= 10 ? $basePrice - 20 : $basePrice;
        stagingAssert(abs((float) ($quote['quote']['subtotal'] ?? -1) - $quantity * $unit) < .001, 'smoke_quantity_price_mismatch');
    }
    $created = previewRequest('confirm_synthetic_order', 'POST', $customerPrefix.'checkout/confirm', $details,
        ['quote_id' => $quote['quote']['id']], $token, 201);
    $replayed = previewRequest('confirm_idempotency', 'POST', $customerPrefix.'checkout/confirm', $details,
        ['quote_id' => $quote['quote']['id']], $token);
    stagingAssert(($replayed['replayed'] ?? null) === true
        && $created['order']['id'] === $replayed['order']['id'], 'smoke_duplicate_order');
    stagingAssert(($created['order']['can_cancel'] ?? false) === true, 'smoke_pre_delivery_cancel_unavailable');
    $cancel = ['revision' => $created['order']['cancellation_revision'], 'client_request_id' => stagingUuid()];
    $canceled = previewRequest('cancel_before_delivery', 'POST', $customerPrefix.'orders/'.$created['order']['id'].'/cancel', $details, $cancel, $token);
    stagingAssert(($canceled['order']['status'] ?? null) === 'canceled', 'smoke_cancellation_failed');
    $replayed = previewRequest('cancel_idempotency', 'POST', $customerPrefix.'orders/'.$created['order']['id'].'/cancel', $details, $cancel, $token);
    stagingAssert(($replayed['replayed'] ?? false) === true, 'smoke_duplicate_cancellation');
    foreach (['dual', 'wholesale'] as $accountRole) {
        $login = previewRequest($accountRole.'_login', 'POST', $customerPrefix.'login', $details,
            $input['access']['customers'][$role][$accountRole]);
        $session = $login['token'];
        $me = previewRequest($accountRole.'_seller_role', 'GET', $customerPrefix.'me', $details,
            token: $session, accountRole: 'seller');
        stagingAssert(($me['account_role'] ?? null) === 'seller', 'smoke_wholesale_role_mismatch');
        previewRequest($accountRole.'_catalog', 'GET', $customerPrefix.'catalog', $details,
            token: $session, accountRole: 'seller');
        previewRequest($accountRole.'_logout', 'POST', $customerPrefix.'logout', $details,
            token: $session, accountRole: 'seller');
    }
    app(TenantExecution::class)->run($store, static function (): void {
        stagingAssert((int) DB::table('products')->where('id', 1)->value('stock') === 250
            && (int) DB::table('sales_order_items')->where('product_id', 1)->sum('reserved_qty') === 0,
            'smoke_stock_not_released');
    });
}
foreach (STAGING_STORES as $role => $details) {
    $other = $role === 'doctor_bike_preview' ? 'altamayoz_preview' : 'doctor_bike_preview';
    previewRequest('cross_store_token_rejected', 'GET', '/api/platform/customer/stores/'.$details['slug'].'/me',
        $details, token: $tokens[$other], expected: 401);
    previewRequest('retail_logout', 'POST', '/api/platform/customer/stores/'.$details['slug'].'/logout',
        $details, token: $tokens[$role]);
}
$activation = ['schema' => 1, 'domain' => STAGING_DOMAIN, 'release' => basename($release),
    'revision' => $savedRelease['source_revision'], 'activated_at' => gmdate('c'),
    'synthetic_only' => true, 'internal_commerce_smoke_passed' => true];
stagingNew(STAGING_PRIVATE.'/shared/active-release.json', json_encode($activation, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
stagingReport(['step' => 'activate', 'complete' => true, 'domain' => STAGING_DOMAIN,
    'revision' => $activation['revision'], 'application_active' => true, 'synthetic_only' => true]);
