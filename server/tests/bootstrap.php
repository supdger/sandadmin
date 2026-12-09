<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/../vendor/autoload.php';

// 与 support/bootstrap.php 同一判定：标记文件在 ⇒ 本检出的 dev 链可用。
if (!defined('SAND_DEV_BUILD')) {
    define('SAND_DEV_BUILD', getenv('SAND_TEST_DEV_BUILD') !== '0' && is_file(__DIR__ . '/../.sand-dev-build'));
}

// 单测统一挂载一张 fake 租约许可：业务测试可继续走 Runtime::next 静态壳，
// 但不会触网、触库，也不会在进程间共享真实发号状态。
$store = new \Sandadmin\Tests\Support\FakeNodeStore(\Sandadmin\Infra\Id\SnowflakeGenerator::EPOCH_MS + 1000);
$store->registerRange(1023, 1023, 'test-deployment', 'fixed');
$witness = new \Sandadmin\Tests\Support\FakeIdWindowWitness($store->targetIdentity());
$witness->addDeployment('test-deployment', 'fixed', 1023, 1023);
$wallMs = (int) floor(microtime(true) * 1000);
$monoMs = intdiv(hrtime(true), 1_000_000);
$lifetimeMs = 3_600_000;
$endMs = $wallMs + $lifetimeMs;
$window = new \Sandadmin\Infra\Id\LeaseWindow(
    1023,
    str_repeat('a', 32),
    random_bytes(32),
    1,
    $wallMs - 1000,
    $endMs,
    $endMs + 5000,
    $monoMs + $lifetimeMs + 5000 - \Sandadmin\Infra\Id\SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS,
    'test-session',
    $store->targetIdentity(),
    $wallMs,
    $monoMs,
);
$generator = new \Sandadmin\Infra\Id\LeasedSnowflake(
    new \Sandadmin\Infra\Id\SnowflakeGenerator(1023),
    $window,
    new class extends \Sandadmin\Infra\Id\IdNodeCommand {
        public function __construct() {}
        public function acquire(int $nodeId): \Sandadmin\Infra\Id\LeaseWindow { throw new LogicException('测试桩不支持领取'); }
        public function acquireAvailable(): ?\Sandadmin\Infra\Id\LeaseWindow { return null; }
        public function renew(\Sandadmin\Infra\Id\LeaseWindow $window): \Sandadmin\Infra\Id\LeaseWindow { return $window; }
        public function release(\Sandadmin\Infra\Id\LeaseWindow $window): void {}
        public function recover(string $evidence): void {}
    },
    10,
    getmypid() ?: 1,
);
\Sandadmin\Infra\Id\SnowflakeRuntime::mount($generator);
