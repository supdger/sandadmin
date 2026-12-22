<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLeaseBackend;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\DatabaseSingleFlightGate;
use Sandadmin\Infra\Lock\ExecutorLiveness;
use Sandadmin\Infra\Lock\LifecycleCoordinator;
use Sandadmin\Infra\Lock\LifecycleLeasePolicy;
use Sandadmin\Infra\Lock\LockOrderGuard;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockUnavailable;

require dirname(__FILE__, 7) . '/vendor/autoload.php';

if ($argc !== 7) {
    fwrite(STDERR, "usage\n");
    exit(2);
}

[, $dbUrl, $requestId, $requestHash, $source, $actorRef, $ownerId] = $argv;

$registry = LockRegistry::fromArray([
    LifecycleLeasePolicy::LIFECYCLE_RESOURCE => ['backend' => 'database'],
    LifecycleLeasePolicy::RELEASE_RESOURCE => ['backend' => 'database'],
]);
$conn = DriverManager::getConnection(DatabaseUrlParser::parse($dbUrl));
$leaseLock = new DatabaseLeaseLock($conn, $registry, $ownerId);
$backend = new DatabaseLeaseBackend($conn, $leaseLock);
$coordinator = new LifecycleCoordinator(
    $backend,
    $registry,
    new DatabaseSingleFlightGate($conn),
    LifecycleLeasePolicy::defaults(),
    new ExecutorLiveness(),
    new LockOrderGuard(),
);

try {
    $claim = $coordinator->begin($requestId, $requestHash, $source, $actorRef);
    if ($claim->idempotentHit()) {
        echo "replay\n";
        exit(0);
    }
    $grant = $claim->requireGrant();
    // 持有一小段真实时间，让其余进程撞进同一个数据库唯一活动槽。
    usleep(1500000);
    echo 'granted:' . $grant->fenceToken() . "\n";
} catch (LockUnavailable $error) {
    echo $error->reason() . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(2);
}
