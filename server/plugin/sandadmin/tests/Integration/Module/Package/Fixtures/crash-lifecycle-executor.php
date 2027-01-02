<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Module\Package\DbalLeasePort;
use Sandadmin\Module\Package\DbalLifecycleQueue;
use Sandadmin\Module\Package\LifecycleLease;

require dirname(__DIR__, 7) . '/vendor/autoload.php';

$argv = $_SERVER['argv'] ?? null;
$publicId = is_array($argv) && is_string($argv[1] ?? null) ? $argv[1] : '';
$url = getenv('SAND_TEST_DB_URL');
$marker = getenv('SAND_CRASH_MARKER');
if ($publicId === '' || !is_string($url) || $url === '' || !is_string($marker) || $marker === '') {
    fwrite(STDERR, "crash fixture arguments missing\n");
    exit(2);
}

$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
$lockConfig = require dirname(__DIR__, 5) . '/config/locks.php';
$resources = is_array($lockConfig) && is_array($lockConfig['resources'] ?? null) ? $lockConfig['resources'] : [];
$registry = LockRegistry::fromArray($resources);
$ownerId = substr(hash('sha256', 'crash-child:' . (string) getmypid()), 0, 32);
$leasePort = new DbalLeasePort(
    new DatabaseLeaseLock($connection, $registry, $ownerId),
    $registry->resource(LifecycleLease::RESOURCE_KEY),
);
$lease = $leasePort->acquire(5000);
if ($lease === null) {
    fwrite(STDERR, "crash fixture could not acquire lifecycle lease\n");
    exit(3);
}
$claimed = (new DbalLifecycleQueue($connection))->claim('crash-child', $lease->fenceToken, $publicId);
if ($claimed === null || $claimed->publicId !== $publicId) {
    fwrite(STDERR, "crash fixture could not claim target request\n");
    exit(4);
}
if (file_put_contents($marker, 'claimed:' . $lease->fenceToken) === false) {
    fwrite(STDERR, "crash fixture marker write failed\n");
    exit(5);
}

// 这里故意 SIGKILL 自己：租约与 running 行已经提交，进程没有机会执行 finish/release。
if (!posix_kill((int) getmypid(), SIGKILL)) {
    fwrite(STDERR, "crash fixture self-kill failed\n");
    exit(6);
}
exit(6);
