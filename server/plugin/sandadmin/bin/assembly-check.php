<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 升级前预检入口：在候选制品的 server/ 里执行，只读核对签名装配、插件账本与插件文件。
// 退出码 0 才允许停服、切换制品和迁移；.env 加载口径与同目录 migrate.php 一致。

$serverRoot = dirname(__DIR__, 3);

require $serverRoot . '/vendor/autoload.php';

$envFile = \Sandadmin\Module\Setup\SetupLayout::fromServerRoot($serverRoot)->envFile;
if (class_exists(\Dotenv\Dotenv::class) && is_file($envFile)) {
    \Dotenv\Dotenv::createUnsafeImmutable(dirname($envFile), basename($envFile))->load();
}

$gssencmode = $serverRoot . '/support/gssencmode.php';
if (is_file($gssencmode)) {
    require_once $gssencmode;
}

try {
    $checked = \Sandadmin\Bootstrap\AssemblyPreflight::check($serverRoot);
} catch (\Throwable $error) {
    fwrite(STDERR, 'FAIL 候选制品预检未通过：' . $error->getMessage() . "\n");
    exit(1);
}

$plugins = $checked['plugins'] === [] ? '无' : implode(',', $checked['plugins']);
echo "PASS 候选制品预检通过（装配 {$checked['release_id']}，受管插件：{$plugins}）\n";
exit(0);
