<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/../../../vendor/autoload.php';

// 与 support/bootstrap.php 同一判定：标记文件在 ⇒ 本检出的 dev 链可用。
if (!defined('SAND_DEV_BUILD')) {
    define('SAND_DEV_BUILD', getenv('SAND_TEST_DEV_BUILD') !== '0' && is_file(__DIR__ . '/../../../.sand-dev-build'));
}

// 单测统一挂载一张 fake 租约许可：业务测试可继续走 Runtime::next 静态壳，
// 但不会触网、触库，也不会在进程间共享真实发号状态。
\Sandadmin\Infra\Id\SnowflakeRuntime::mount(\Sandadmin\Tests\Support\FakeSnowflakeFactory::create());
