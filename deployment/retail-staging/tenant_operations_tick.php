<?php

declare(strict_types=1);

use App\Tenancy\Operations\TenantOperations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

ini_set('display_errors', '0');
umask(0077);
ob_start();
const PROVISIONING_ROOT = '/home/u227071417/retail-platform-staging';
const PROVISIONING_DOMAIN = 'retail-platform.dr-bike.shop';
const PROVISIONING_DATABASE = 'u227071417_rp_central';

function requireProvisioningScope(bool $condition, string $reason): void
{
    if (! $condition) {
        throw new RuntimeException($reason);
    }
}

function readProvisioningManifest(string $path): array
{
    requireProvisioningScope(is_file($path) && ! is_link($path), 'manifest_unavailable');

    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}

try {
    $mode = $argv[1] ?? '';
    requireProvisioningScope(PHP_SAPI === 'cli' && in_array($mode, ['--dry-run', '--run', '--account-mail'], true), 'explicit_cli_mode_required');
    $shared = PROVISIONING_ROOT.'/shared';
    requireProvisioningScope(realpath($shared) === $shared, 'private_scope_changed');
    $active = readProvisioningManifest($shared.'/active-release.json');
    requireProvisioningScope(($active['domain'] ?? '') === PROVISIONING_DOMAIN
        && preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$/D', $active['release'] ?? '') === 1, 'invalid_active_release');
    $release = PROVISIONING_ROOT.'/releases/'.$active['release'];
    requireProvisioningScope(realpath($release) === $release && ! is_file($release.'/bootstrap/cache/config.php'), 'release_configuration_changed');
    $manifest = readProvisioningManifest($release.'/staging-release.json');
    requireProvisioningScope($manifest['private_release'] === $release && $manifest['domain'] === PROVISIONING_DOMAIN
        && $manifest['source_revision'] === $active['revision'], 'release_scope_changed');
    require $release.'/vendor/autoload.php';
    $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    requireProvisioningScope(($env['PLATFORM_MODE'] ?? '') === 'platform'
        && ($env['APP_URL'] ?? '') === 'https://'.PROVISIONING_DOMAIN
        && ($env['PLATFORM_DB_DATABASE'] ?? '') === PROVISIONING_DATABASE
        && ($env['PLATFORM_DB_USERNAME'] ?? '') === PROVISIONING_DATABASE
        && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden', 'isolated_configuration_required');
    $app = require $release.'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $db = DB::connection('platform');
    $claim = readProvisioningManifest($shared.'/database-claim.json');
    requireProvisioningScope($db->selectOne('SELECT DATABASE() AS db')->db === PROVISIONING_DATABASE
        && $db->table('_retail_platform_identity')->first()->resource_uuid === $claim['databases']['central']['resource_uuid'], 'central_identity_changed');
    if ($mode === '--account-mail') {
        $exit = $kernel->call('platform:account-mail');
        ob_end_clean();
        echo $kernel->output();
        exit($exit);
    }
    $report = [
        'worker' => 'tenant-operations',
        'central_verified' => true,
        'allocator_available' => $app->make(TenantOperations::class)->canQueueOrganizationProvision(),
        'ready_jobs' => 0,
        'ran_worker' => false,
    ];
    if ($mode === '--run') {
        $lockPath = $shared.'/retail-tenant-operations.lock';
        requireProvisioningScope(! is_link($lockPath), 'worker_lock_linked');
        $lock = fopen($lockPath, 'c');
        requireProvisioningScope(is_resource($lock), 'worker_lock_unavailable');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            ob_end_clean();
            echo json_encode(['worker' => 'tenant-operations', 'already_running' => true], JSON_THROW_ON_ERROR).PHP_EOL;
            exit(0);
        }
    }
    $report['ready_jobs'] = $db->table('platform_jobs')->where('queue', 'tenant-operations')
        ->where('available_at', '<=', time())
        ->where(fn ($query) => $query->whereNull('reserved_at')->orWhere('reserved_at', '<=', time() - 2100))->count();
    if ($mode === '--run' && $report['allocator_available'] && $report['ready_jobs'] > 0) {
        requireProvisioningScope($kernel->call('queue:work', [
            'connection' => 'platform', '--queue' => 'tenant-operations', '--stop-when-empty' => true,
            '--max-jobs' => 1, '--timeout' => 1800, '--tries' => 3,
        ]) === 0, 'tenant_worker_exit_failed');
        $report['ran_worker'] = true;
    }
    while (ob_get_level()) ob_end_clean();
    echo json_encode($report + ['finished_at' => gmdate(DATE_ATOM)], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    $reason = $error->getMessage();
    echo json_encode(['worker' => 'tenant-operations', 'error' => preg_match('/^[a-z_]{1,80}$/D', $reason)
        ? $reason : 'tenant_worker_failed'], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(3);
}
