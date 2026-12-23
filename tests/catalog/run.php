<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

require_once __DIR__ . '/lib/CatalogValidator.php';

$root = dirname(__DIR__, 2);
$rootKeyIds = readKeyIds($root . '/server/plugin/sandadmin/config/package-trust-root.json');
$fixtureKeyIds = array_values(array_unique([
    ...$rootKeyIds,
    ...readKeyIds($root . '/server/plugin/sandadmin/config/package-trust-test-keys.json'),
]));
$schemaFile = $root . '/docs/contracts/catalog.schema.json';
$officialValidator = new CatalogValidator($schemaFile, $rootKeyIds);
$fixtureValidator = new CatalogValidator($schemaFile, $fixtureKeyIds);

/** @return list<string> */
function readKeyIds(string $file): array
{
    $json = file_get_contents($file);
    if (!is_string($json)) {
        return [];
    }
    $trust = json_decode($json, true);
    if (!is_array($trust)) {
        return [];
    }
    $revoked = [];
    foreach (($trust['revoked_kids'] ?? []) as $kid) {
        if (is_string($kid)) {
            $revoked[$kid] = true;
        }
    }
    $ids = [];
    foreach (($trust['keys'] ?? []) as $key) {
        if (is_array($key) && isset($key['kid']) && is_string($key['kid']) && !isset($revoked[$key['kid']])) {
            $ids[] = $key['kid'];
        }
    }

    return array_values(array_unique($ids));
}

$failures = [];
$passes = [];

$recordPass = static function (string $name) use (&$passes): void {
    $passes[] = $name;
};
$recordFail = static function (string $name, string $detail) use (&$failures): void {
    $failures[] = $name . '：' . $detail;
};

$assertValidCatalog = static function (string $name, string $file, ?CatalogValidator $validator = null) use ($fixtureValidator, $recordPass, $recordFail): void {
    $result = ($validator ?? $fixtureValidator)->validateFile($file);
    if ($result['errors'] === []) {
        $recordPass($name);
        return;
    }
    $recordFail($name, implode('；', $result['errors']));
};

$assertInvalidCatalog = static function (string $name, string $file, string $expected) use ($fixtureValidator, $recordPass, $recordFail): void {
    $result = $fixtureValidator->validateFile($file);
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

$assertCatalogRejects = static function (string $name, array $catalog, string|array $expectedFragments) use ($fixtureValidator, $recordPass, $recordFail): void {
    $result = $fixtureValidator->validateCatalog($catalog);
    if ($result['errors'] === []) {
        $recordFail($name, '非法目录数据未被拦截');
        return;
    }
    foreach ((array) $expectedFragments as $expected) {
        $matched = false;
        foreach ($result['errors'] as $error) {
            if (str_contains($error, $expected)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            $recordFail($name, '未命中预期错误「' . $expected . '」，实际：' . implode('；', $result['errors']));
            return;
        }
    }
    $recordPass($name);
};

$assertValidCatalog('正式 catalog.json 符合 schema 与语义规则', $root . '/catalog.json', $officialValidator);

$officialFixture = $officialValidator->validateFile(__DIR__ . '/fixtures/valid/market-multi-plugin.json');
$devKeyRejected = false;
foreach ($officialFixture['errors'] as $error) {
    if (str_contains($error, '不在内核信任根公钥标识集合内：official-test-')) {
        $devKeyRejected = true;
        break;
    }
}
if ($devKeyRejected) {
    $recordPass('开发测试钥不得冒充正式目录信任根');
} else {
    $recordFail('开发测试钥不得冒充正式目录信任根', '正式目录校验未拒绝 development-only 公钥');
}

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
    'self-declared-untrusted-source.json' => '必须硬编码锁定为 github.com',
    'nonstandard-release-port.json' => '必须省略端口并使用 HTTPS 默认 443 端口',
    'signature-untrusted-source.json' => '.signature.signature_url 来源不在可信发布源内',
    'sbom-untrusted-source.json' => '.sbom.download_url 来源不在可信发布源内',
    'extra-trusted-source.json' => '首期必须且只能登记规范 GitHub Release 来源',
    'reserved-alias.json' => '命中保留字或保留别名',
    'reserved-table-prefix-alias.json' => '命中保留字或保留别名',
    'normalized-name-conflict.json' => '规范化命名冲突',
    'table-prefix-containment.json' => '表前缀存在包含冲突',
    'dependency-version-range-mismatch.json' => '依赖版本范围无匹配',
    'dependency-cycle.json' => '存在多插件依赖环',
    'dependency-uninstallable-release.json' => '依赖版本无可安装组合',
    'dependency-mysql-missing-support.json' => 'mysql 无未退役可安装组合',
    'dependency-retired-only.json' => '无未退役可安装组合',
    'numeric-self-dependency.json' => '插件不能依赖自身',
];
foreach ($invalidExpectations as $file => $expected) {
    $assertInvalidCatalog('非法夹具 ' . $file, __DIR__ . '/fixtures/invalid/' . $file, $expected);
}

$validCatalogResult = $fixtureValidator->validateFile(__DIR__ . '/fixtures/valid/market-multi-plugin.json');
$validCatalog = $validCatalogResult['data'];
if (!is_array($validCatalog)) {
    $recordFail('规范化 URL 与信任根变异测试', '合法夹具无法作为变异基准');
} else {
    $urlCases = [
        'ZIP 点段路径' => ['artifact', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/../sand-iam-1.0.0.zip'],
        'ZIP 编码穿越路径' => ['artifact', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/%2e%2e/sand-iam-1.0.0.zip'],
        'ZIP 空路径段' => ['artifact', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0//sand-iam-1.0.0.zip'],
        '分离签名点段路径' => ['signature', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/../sand-iam-1.0.0.zip.sig'],
        '分离签名编码穿越路径' => ['signature', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/%2E%2E/sand-iam-1.0.0.zip.sig'],
        '分离签名空路径段' => ['signature', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0//sand-iam-1.0.0.zip.sig'],
        'SBOM 点段路径' => ['sbom', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/../sand-iam-1.0.0.cdx.json'],
        'SBOM 编码穿越路径' => ['sbom', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0/%2e%2E/sand-iam-1.0.0.cdx.json'],
        'SBOM 空路径段' => ['sbom', 'https://github.com/supdger/sand-iam/releases/download/v1.0.0//sand-iam-1.0.0.cdx.json'],
    ];
    foreach ($urlCases as $caseName => [$artifactKind, $badUrl]) {
        $mutated = $validCatalog;
        if ($artifactKind === 'artifact') {
            $mutated['plugins'][0]['versions'][0]['artifact']['download_url'] = $badUrl;
        } elseif ($artifactKind === 'signature') {
            $mutated['plugins'][0]['versions'][0]['artifact']['signature']['signature_url'] = $badUrl;
        } else {
            $mutated['plugins'][0]['versions'][0]['artifact']['sbom']['download_url'] = $badUrl;
        }
        $assertCatalogRejects('非法工件 ' . $caseName, $mutated, ['字符串格式不符合 pattern', '路径未规范化']);
    }

    $selfDeclaredKey = $validCatalog;
    $selfDeclaredKey['distribution']['signature']['trusted_key_ids'][] = 'self-declared-release-key';
    $selfDeclaredKey['plugins'][0]['versions'][0]['artifact']['signature']['key_id'] = 'self-declared-release-key';
    $assertCatalogRejects('目录自报公钥不能替代内核信任根', $selfDeclaredKey, '不在内核信任根公钥标识集合内');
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
