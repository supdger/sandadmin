<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\NoopSecondFactor;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Auth\PasswordRecoveryService;
use Sandadmin\Module\Auth\RecoveryQueueCipher;
use Sandadmin\Task\SystemClock;

require __DIR__ . '/../../../../vendor/autoload.php';

if ($argc < 4) {
    exit(1);
}
[, $url, $account, $channel] = $argv;
$nodeId = is_numeric($argv[4] ?? null) ? (int) $argv[4] : 1;
try {
    SnowflakeRuntime::reset();
    SnowflakeRuntime::mount(new SnowflakeGenerator($nodeId, new SystemClock(), 10));
    $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    $service = new PasswordRecoveryService(
        $connection,
        [],
        new NoopSecondFactor(),
        new RecoveryQueueCipher(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
    );
    exit($service->processProof($account, $channel) ? 0 : 2);
} catch (Throwable) {
    exit(3);
}
