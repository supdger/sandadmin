#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 发布构建注入前的信任根静态校验；不依赖 vendor，构建脚本在导出副本
// 安装依赖前也能执行。--require-official 用于发布正式信任根，拒绝空 keys
// 与 official-test- 测试钥（测试钥本就不会通过 official 源校验）。

require_once __DIR__ . '/../server/plugin/sandadmin/src/Module/Package/PackageTrustKey.php';
require_once __DIR__ . '/../server/plugin/sandadmin/src/Module/Package/PackageTrustSet.php';
require_once __DIR__ . '/../server/plugin/sandadmin/src/Module/Package/PackageTrustFile.php';
require_once __DIR__ . '/../server/plugin/sandadmin/src/Module/Package/PackageText.php';

use Sandadmin\Module\Package\PackageText;
use Sandadmin\Module\Package\PackageTrustFile;
use Sandadmin\Module\Package\PackageTrustKey;

$file = null;
$requireOfficial = false;
for ($i = 1; $i < count($argv); $i++) {
    if ($argv[$i] === '--require-official') {
        $requireOfficial = true;
        continue;
    }
    if (str_starts_with((string) $argv[$i], '--')) {
        fwrite(STDERR, PackageText::message('trust_checker_unknown_option', ['option' => (string) $argv[$i]]) . "\n");
        exit(2);
    }
    if ($file !== null) {
        fwrite(STDERR, PackageText::message('trust_checker_one_file') . "\n");
        exit(2);
    }
    $file = (string) $argv[$i];
}
if ($file === null) {
    fwrite(STDERR, PackageText::message('trust_checker_usage') . "\n");
    exit(2);
}

$trusted = PackageTrustFile::load($file, PackageTrustKey::SOURCE_OFFICIAL, false);
$problems = $trusted->problems();
$hasActiveOfficial = false;
foreach ($trusted->keys() as $key) {
    if (!$trusted->isRevoked($key->kid)) {
        $hasActiveOfficial = true;
        break;
    }
}
if ($requireOfficial && !$hasActiveOfficial) {
    $problems[] = 'missing_official_key';
}
if ($problems !== []) {
    fwrite(STDERR, PackageText::message($requireOfficial ? 'trust_root_required' : 'trust_root_invalid') . "\n");
    foreach (array_values(array_unique($problems)) as $problem) {
        fwrite(STDERR, '  ' . $problem . "\n");
    }
    exit(1);
}

echo PackageText::message('trust_root_ok') . "\n";
exit(0);
