<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/lib/CatalogValidator.php';

$root = dirname(__DIR__, 2);
$validator = new CatalogValidator($root . '/docs/contracts/catalog.schema.json');
$failures = [];
$passes = [];

$recordPass = static function (string $name) use (&$passes): void {
    $passes[] = $name;
};
$recordFail = static function (string $name, string $detail) use (&$failures): void {
    $failures[] = $name . '：' . $detail;
};

$assertValidCatalog = static function (string $name, string $file) use ($validator, $recordPass, $recordFail): void {
    $result = $validator->validateFile($file);
    if ($result['errors'] === []) {
        $recordPass($name);
        return;
    }
    $recordFail($name, implode('；', $result['errors']));
};

$assertInvalidCatalog = static function (string $name, string $file, string $expected) use ($validator, $recordPass, $recordFail): void {
    $result = $validator->validateFile($file);
    if ($result['errors'] === []) {
        $recordFail($name, '非法夹具未被拦截');
        return;
    }
    foreach ($result['errors'] as $error) {
        if (str_contains($error, $expected)) {
            $recordPass($name);
            return;
        }
    }
    $recordFail($name, '未命中预期错误「' . $expected . '」，实际：' . implode('；', $result['errors']));
};

$assertValidCatalog('正式 catalog.json 符合 schema 与语义规则', $root . '/catalog.json');

$official = json_decode((string) file_get_contents($root . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
$placeholderHits = [];
$scanPlaceholders = static function (mixed $value, string $path = '$') use (&$scanPlaceholders, &$placeholderHits): void {
    if (is_string($value)) {
        $lower = strtolower($value);
        foreach (['todo', 'tbd', 'example.com', 'placeholder', 'dummy', 'fake', 'changeme'] as $token) {
            if (str_contains($lower, $token)) {
                $placeholderHits[] = $path . ' 含占位词 ' . $token;
            }
        }
        return;
    }
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            $scanPlaceholders($child, $path . '.' . (string) $key);
        }
    }
};
$scanPlaceholders($official);
if ($placeholderHits === []) {
    $recordPass('正式 catalog.json 无占位词或示例域名');
} else {
    $recordFail('正式 catalog.json 占位扫描', implode('；', $placeholderHits));
}

$hashHits = [];
$scanHashes = static function (mixed $value, string $path = '$') use (&$scanHashes, &$hashHits): void {
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            $childPath = $path . '.' . (string) $key;
            if (is_string($child) && is_string($key) && str_ends_with($key, 'sha256')) {
                if (preg_match('/^(.)\1{63}$/', $child) === 1 || preg_match('/^(0123456789abcdef)+/i', $child) === 1) {
                    $hashHits[] = $childPath . ' 疑似假 SHA-256';
                }
            }
            $scanHashes($child, $childPath);
        }
    }
};
$scanHashes($official);
if ($hashHits === []) {
    $recordPass('正式 catalog.json 无假 SHA-256 模式');
} else {
    $recordFail('正式 catalog.json 假摘要扫描', implode('；', $hashHits));
}

foreach (glob(__DIR__ . '/fixtures/valid/*.json') ?: [] as $file) {
    $assertValidCatalog('合法夹具 ' . basename($file), $file);
}

$invalidExpectations = [
    'missing-sha256.json' => '.sha256 缺少必填字段',
    'missing-signature.json' => '.signature 缺少必填字段',
    'non-https-download.json' => '必须使用 HTTPS',
    'untrusted-source.json' => '来源不在可信发布源内',
    'database-version-too-low.json' => '低于宿主底线',
    'database-driver-unsupported.json' => '不在允许枚举内',
    'missing-unsupported-database-notice.json' => '缺少 mysql 不兼容提示',
    'reserved-slug.json' => '命中保留字',
    'unknown-dependency.json' => '依赖目录中不存在的插件',
    'missing-trusted-key.json' => '必须登记至少一个可信公钥标识',
    'retired-missing-retirement.json' => '必须携带退役说明',
    'version-with-prerelease.json' => '.version 字符串格式不符合 pattern',
];
foreach ($invalidExpectations as $file => $expected) {
    $assertInvalidCatalog('非法夹具 ' . $file, __DIR__ . '/fixtures/invalid/' . $file, $expected);
}

$residue = array_merge(
    glob(__DIR__ . '/*.tmp') ?: [],
    glob(__DIR__ . '/fixtures/*/*.tmp') ?: [],
    is_dir(__DIR__ . '/tmp') ? [__DIR__ . '/tmp'] : [],
);
if ($residue === []) {
    $recordPass('测试无临时文件残留');
} else {
    $recordFail('测试临时残留', implode('、', $residue));
}

foreach ($passes as $pass) {
    echo "PASS {$pass}\n";
}
foreach ($failures as $failure) {
    echo "FAIL {$failure}\n";
}

echo 'SUMMARY PASS=' . count($passes) . ' FAIL=' . count($failures) . "\n";
exit($failures === [] ? 0 : 1);
