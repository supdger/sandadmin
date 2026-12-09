<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Auth\AuthException;
use Sandadmin\Module\Auth\NoopSecondFactor;
use Sandadmin\Module\Auth\PasswordRecoveryService;

require dirname(__DIR__, 3) . '/bootstrap.php';

$token = $argv[1] ?? '';
$newPassword = $argv[2] ?? '';
$url = getenv('SAND_TEST_DB_URL');
if (!is_string($url) || $url === '') {
    exit(64);
}
$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
try {
    (new PasswordRecoveryService($connection, [], new NoopSecondFactor()))->resetPassword($token, $newPassword);
    exit(0);
} catch (AuthException) {
    exit(2);
} catch (Throwable) {
    exit(1);
}
