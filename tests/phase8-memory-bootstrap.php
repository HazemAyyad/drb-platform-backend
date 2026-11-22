<?php

// Explicit, reviewed RAM-only test entry. It does not boot Laravel or open a DB.
$root = dirname(__DIR__);
foreach (['.env', '.env.testing', 'bootstrap/cache/config.php'] as $relative) {
    if (is_file($root.'/'.$relative)) {
        throw new RuntimeException('RAM tests refuse dotenv/config-cache files.');
    }
}
if (getenv('RETAIL_PHASE8_MEMORY_TESTS') !== '1'
    || getenv('APP_ENV') !== 'testing'
    || getenv('PLATFORM_MODE') !== 'platform'
    || getenv('PLATFORM_DB_DRIVER') !== 'sqlite'
    || getenv('PLATFORM_DB_DATABASE') !== ':memory:'
    || getenv('PHASE3_MYSQL_CONFIG')) {
    throw new RuntimeException('Only the explicit RAM-only Phase 8 configuration is allowed.');
}
require $root.'/vendor/autoload.php';
