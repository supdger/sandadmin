<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\SandIam\SandIamConfig;
use Sandadmin\Module\SandIam\SandIamException;
use Sandadmin\Module\SandIam\SandIamKernel;
use Sandadmin\Task\SystemClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (count($argv) !== 9) {
    fwrite(STDERR, "usage: worker <db-url> <client-id> <client-secret> <code> <redirect-uri> <verifier> <start-unix-float> <result-file>\n");
    exit(64);
}
[, $dbUrl, $clientId, $clientSecret, $code, $redirectUri, $verifier, $startAt, $resultFile] = $argv;
$start = (float) $startAt;
while (microtime(true) < $start) {
    usleep(500);
}
$connection = DriverManager::getConnection(DatabaseUrlParser::parse($dbUrl));
SnowflakeRuntime::mount(new SnowflakeGenerator(1023, new SystemClock(), 10));
$kernel = SandIamKernel::fromConnection(
    $connection,
    EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('k', 32)), ''),
    new SandIamConfig('https://iam.example.test', 'sandiam'),
);
try {
    $kernel->oauth->token([
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $redirectUri,
        'code_verifier' => $verifier,
    ]);
    file_put_contents($resultFile, 'success');
    exit(0);
} catch (SandIamException $error) {
    file_put_contents($resultFile, $error->oauthError);
    exit($error->oauthError === 'invalid_grant' ? 2 : 3);
} catch (Throwable $error) {
    file_put_contents($resultFile, $error::class . ':' . $error->getMessage());
    exit(4);
}
