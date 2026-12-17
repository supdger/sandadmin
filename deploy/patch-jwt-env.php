<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// Docker 生产镜像专用：把 composer 生成的 JWT 占位符改成环境变量读取。
// 明文密钥只进容器环境，不进镜像层；宿主机裸装仍由 install.php 写入随机值。

if ($argc !== 2) {
    fwrite(STDERR, "用法：php deploy/patch-jwt-env.php <jwt-app.php>\n");
    exit(2);
}
$file = $argv[1];
$content = file_get_contents($file);
if (!is_string($content)) {
    fwrite(STDERR, "FAIL JWT 配置不可读：{$file}\n");
    exit(1);
}
$content = preg_replace(
    "~'access_secret_key'\s*=>\s*'[^']*'~",
    "'access_secret_key' => env('JWT_ACCESS_SECRET_KEY', '')",
    $content,
    1,
    $accessCount,
);
if (!is_string($content) || $accessCount !== 1) {
    fwrite(STDERR, "FAIL JWT access 配置字段非法：{$file}\n");
    exit(1);
}
$content = preg_replace(
    "~'refresh_secret_key'\s*=>\s*'[^']*'~",
    "'refresh_secret_key' => env('JWT_REFRESH_SECRET_KEY', '')",
    $content,
    1,
    $refreshCount,
);
if (!is_string($content) || $refreshCount !== 1) {
    fwrite(STDERR, "FAIL JWT refresh 配置字段非法：{$file}\n");
    exit(1);
}
if (file_put_contents($file, $content, LOCK_EX) === false) {
    fwrite(STDERR, "FAIL JWT 配置写入失败：{$file}\n");
    exit(1);
}
echo "PASS JWT 配置已切换为容器环境变量\n";
