#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Module\Setup\SetupEnvironment;

require '/opt/sandadmin/server/vendor/autoload.php';

/** 从环境原样读取；口令绝不裁剪、拼接打印或写入命令行。 */
$env = static function (string $key): string {
    $value = getenv($key);

    return is_string($value) ? $value : '';
};

$values = [
    'APP_ENV' => 'production',
    'DB_TYPE' => $env('SAND_DB_TYPE'),
    'DB_HOST' => $env('SAND_DB_HOST'),
    'DB_PORT' => $env('SAND_DB_PORT'),
    'DB_NAME' => $env('SAND_DB_NAME'),
    'DB_USER' => $env('SAND_DB_USER'),
    'DB_PASSWORD' => $env('SAND_INSTALL_DB_PASSWORD'),
    'DB_TLS_MODE' => 'verify-full',
    'DB_TLS_CA' => '/run/db-tls/ca.crt',
];

$deadline = microtime(true) + 110.0;
$lastError = '';
do {
    try {
        $pdo = SetupEnvironment::connectDatabase($values);
        $statement = $pdo->query('SELECT 1');
        if ($statement !== false) {
            fwrite(STDOUT, "database is ready; starting install\n");
            exit(0);
        }
        $lastError = 'SELECT 1 未返回结果';
    } catch (Throwable $error) {
        $lastError = $error->getMessage();
        $dbPassword = $values['DB_PASSWORD'];
        if ($dbPassword !== '') {
            $lastError = str_replace($dbPassword, '[redacted]', $lastError);
        }
    }
    usleep(500000);
} while (microtime(true) < $deadline);

fwrite(STDERR, "database was not ready within 110 seconds; install refused to start. last error: " . $lastError . "\n");
exit(2);
