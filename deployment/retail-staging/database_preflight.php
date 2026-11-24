<?php

declare(strict_types=1);

// Standalone read-only check: no Laravel, schema creation, or unselected DB access.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$expected = [
    'central' => 'u227071417_rp_central',
    'doctor_bike_preview' => 'u227071417_rp_bike',
    'altamayoz_preview' => 'u227071417_rp_tamayoz',
];
try {
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    if (($input['domain'] ?? null) !== 'retail-platform.dr-bike.shop') {
        throw new RuntimeException('scope');
    }
    $transport = $input['transport'] ?? 'socket';
    if (! in_array($transport, ['socket', 'tcp'], true)) {
        throw new RuntimeException('scope');
    }
    $results = [];
    foreach ($expected as $role => $name) {
        $profile = $input[$role] ?? [];
        if (($profile['database'] ?? null) !== $name || ($profile['username'] ?? null) !== $name
            || ($profile['host'] ?? null) !== 'localhost' || ($profile['port'] ?? null) !== 3306
            || !is_string($profile['password'] ?? null) || $profile['password'] === '') {
            throw new RuntimeException('scope');
        }
        try {
            $pdo = new PDO('mysql:host='.($transport === 'tcp' ? '127.0.0.1' : 'localhost').';port=3306;dbname='.$name.';charset=utf8mb4',
                $name, $profile['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 15, PDO::ATTR_EMULATE_PREPARES => false]);
            if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $name) {
                throw new RuntimeException('scope');
            }
            $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
            $results[] = ['role' => $role, 'database' => $name, 'connected' => true,
                'table_count' => count($tables)];
        } catch (PDOException $error) {
            // PDO messages can include connection details. Only expose SQLSTATE.
            $state = (string) $error->getCode();
            $reason = 'unclassified';
            foreach (['resource temporarily unavailable', 'connection refused', 'no such file or directory',
                'permission denied', 'too many open files', 'connection timed out', 'access denied'] as $known) {
                if (str_contains(strtolower($error->getMessage()), $known)) {
                    $reason = str_replace(' ', '_', $known);
                }
            }
            $results[] = ['role' => $role, 'database' => $name, 'connected' => false,
                'sqlstate' => preg_match('/^[A-Z0-9]{5}$/', $state) ? $state : 'unknown',
                'vendor_code' => $error->errorInfo[1] ?? null, 'reason' => $reason];
        } finally {
            $pdo = null;
        }
    }
    $ready = count(array_filter($results, static fn (array $row): bool =>
        $row['connected'] && $row['table_count'] === 0)) === count($expected);
    echo json_encode(['domain' => $input['domain'], 'read_only' => true, 'transport' => $transport,
        'all_empty' => $ready, 'databases' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
    exit($ready ? 0 : 2);
} catch (Throwable $error) {
    echo '{"error":"preflight_scope_or_input_rejected"}'.PHP_EOL;
    exit(3);
}
