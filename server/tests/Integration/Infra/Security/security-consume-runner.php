<?php

declare(strict_types=1);

use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Security\DbalMfaStore;

require __DIR__ . '/../../../../vendor/autoload.php';

if ($argc < 5) {
    exit(1);
}
[, $url, $mode, $userId] = $argv;
try {
    $store = new DbalMfaStore(new ProcessDatabase(['url' => $url]));
    $consumed = match ($mode) {
        'totp' => $store->consumeTotpCounter((int) $userId, (int) $argv[4], (int) $argv[5]),
        'recovery' => $store->consumeRecoveryCode((int) $userId, (string) $argv[4]),
        default => false,
    };
    exit($consumed ? 0 : 2);
} catch (Throwable) {
    exit(1);
}
