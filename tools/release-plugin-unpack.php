#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 正式发行包受管插件注入：只接受已验签的离线 zip，签名侧车固定为 <zip>.sig。
// 验签先于解包；载荷写入发布导出树 server/plugin/<app>/，zip 与签名不进制品。
//   php tools/release-plugin-unpack.php --src <发布导出树> <plugin.zip> [...]
// stdout 只输出逗号分隔的插件 app 列表，供 build-release.sh 生成受管集合。

use Sandadmin\Infra\File\SafeFs;
use Sandadmin\Module\Package\PackageArchive;
use Sandadmin\Module\Package\PackageSignature;
use Sandadmin\Module\Package\PackageTrustStore;

$args = $_SERVER['argv'];
array_shift($args);
$src = null;
$packages = [];
for ($i = 0, $count = count($args); $i < $count; $i++) {
    if ($args[$i] === '--src') {
        $src = $args[++$i] ?? null;
        continue;
    }
    if (str_starts_with((string) $args[$i], '--')) {
        fwrite(STDERR, "FAIL 未知参数：{$args[$i]}\n");
        exit(2);
    }
    $packages[] = (string) $args[$i];
}
if (!is_string($src) || $src === '' || !is_dir($src . '/server') || $packages === []) {
    fwrite(STDERR, "FAIL 用法：php tools/release-plugin-unpack.php --src <发布导出树> <plugin.zip> [...]\n");
    exit(2);
}

require $src . '/server/vendor/autoload.php';

$apps = [];
foreach ($packages as $package) {
    if (!is_file($package)) {
        fwrite(STDERR, "FAIL 受管插件包不存在：{$package}\n");
        exit(1);
    }
    $signatureFile = $package . '.sig';
    if (!is_file($signatureFile)) {
        fwrite(STDERR, "FAIL 受管插件包缺少分离签名：{$signatureFile}\n");
        exit(1);
    }

    try {
        $trustStore = PackageTrustStore::forRepo($src, $src . '/server/build-manifest.json');
        $signature = PackageSignature::checkPackage($package, $signatureFile, $trustStore->load(), false);
        if ($signature['problems'] !== [] || !$signature['verified']) {
            fwrite(STDERR, 'FAIL 受管插件包验签失败：' . implode('；', $signature['problems']) . "\n");
            exit(1);
        }
        $seen = PackageArchive::inspect($package, null);
        if ($seen['manifest'] === null || $seen['payload'] === null) {
            fwrite(STDERR, 'FAIL 受管插件包检查失败：' . implode('；', $seen['problems']) . "\n");
            exit(1);
        }
        $app = $seen['manifest']->app;
        if (in_array($app, $apps, true)) {
            fwrite(STDERR, "FAIL 受管插件包重复：{$app}\n");
            exit(1);
        }
        $target = $src . '/server/plugin/' . $app;
        if (file_exists($target) || is_link($target)) {
            fwrite(STDERR, "FAIL 发布源码树已存在同名插件，拒绝用 zip 覆盖：{$app}\n");
            exit(1);
        }
        PackageArchive::unpack($package, $seen['payload'], $target, $seen['manifest']);
        // 已验签 zip 是该插件前端的唯一权威；清掉导出树里随源码带入的同名单元，
        // 否则构建期收集器会把它们当未受管文件并拒绝覆盖。
        $collectedRoot = $src . '/admin-web/src/plugins';
        if (is_dir($collectedRoot)) {
            SafeFs::removeTreeGuarded($collectedRoot . '/' . $app, [$collectedRoot]);
        }
        $apps[] = $app;
    } catch (Throwable $error) {
        fwrite(STDERR, 'FAIL 受管插件包注入失败：' . $error->getMessage() . "\n");
        exit(1);
    }
}

echo implode(',', $apps);
