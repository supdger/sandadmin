<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/../vendor/autoload.php';

// 测试库固定一把找回出箱加密钥匙，只覆盖本进程没有配置时的缺口；不代表生产默认值。
if ((getenv('SAND_RECOVERY_QUEUE_KEY') === false || getenv('SAND_RECOVERY_QUEUE_KEY') === '') && extension_loaded('sodium') && defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES')) {
    putenv('SAND_RECOVERY_QUEUE_KEY=' . base64_encode(str_repeat('k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
}

// 与 support/bootstrap.php 同一判定：标记文件在 ⇒ 本检出的 dev 链可用。
if (!defined('SAND_DEV_BUILD')) {
    define('SAND_DEV_BUILD', getenv('SAND_TEST_DEV_BUILD') !== '0' && is_file(__DIR__ . '/../.sand-dev-build'));
}

// 单测统一挂载一张 fake 租约许可：业务测试可继续走 Runtime::next 静态壳，
// 但不会触网、触库，也不会在进程间共享真实发号状态。
\Sandadmin\Infra\Id\SnowflakeRuntime::mount(\Sandadmin\Tests\Support\FakeSnowflakeFactory::create());
