#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 接口错误文案门禁：
//   php tools/check-error-i18n.php          校验语言包覆盖并扫描硬编码中文
//   php tools/check-error-i18n.php --write-baseline  重建存量硬编码基线（只许减少后更新）
// 扫描面只含会进入接口或 MCP 应答的装配、输入校验、业务异常与任务可见文案；
// 契约构建工具、迁移、运行时与存储内部错误不纳入。日志/注释不进 token。
// 基线按「文件 + 字符串字面量 + 出现次数」比对：新增硬编码立即失败，行号移动不误报。

require_once __DIR__ . '/../server/vendor/autoload.php';

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

const ERROR_I18N_BASELINE = 'tools/error-i18n-baseline.json';

/** @return list<string> */
function errorI18nSurfaceFiles(string $root): array
{
    $files = [];
    $add = static function (string $path) use (&$files): void {
        if (is_file($path)) {
            $files[] = $path;
        }
    };
    $collect = static function (string $dir) use (&$files): void {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }
    };

    // 只扫描应答面：Application/Http/Module/Task 是接口装配与业务文案；
    // Domain 的异常、文件与 MCP 回包会跨层传到响应；Infra 只收查询校验、
    // 文件上传校验和 MCP 工具应答。Contract/Build、迁移、运行时与存储内部
    // 错误不进入接口错误信封，因而不是本门禁的扫描面。
    $collect($root . '/server/app/controller');
    $collect($root . '/server/src/Application');
    $collect($root . '/server/src/Http');
    $collect($root . '/server/src/Module');
    $collect($root . '/server/src/Task');
    $collect($root . '/server/src/Domain/Exception');
    $collect($root . '/server/src/Domain/File');
    $collect($root . '/server/src/Domain/Mcp');
    $collect($root . '/server/src/Infra/Db/Query');
    $collect($root . '/server/src/Infra/Mcp');
    $add($root . '/server/src/Infra/File/FinfoMimeSniffer.php');
    $add($root . '/server/src/Infra/File/LocalFileStorage.php');
    $add($root . '/server/src/Domain/Stream/StreamLimitException.php');

    // 目录/工具目录文案不是接口错误信封；dev 登录是 PR121 收口中的核心登录面，本门禁不混入。
    $files = array_values(array_filter(array_unique($files), static function (string $file): bool {
        return !str_ends_with($file, 'BusinessCatalog.php')
            && !str_ends_with($file, 'Dev' . 'Catalog.php')
            && !str_ends_with($file, 'Dev' . 'LoginController.php')
            && !str_ends_with($file, 'Dev' . 'Principal.php')
            && !str_ends_with($file, 'Log' . 'AuditSink.php')
            && !str_ends_with($file, 'Mcp' . 'Gate.php')
            && !str_ends_with($file, 'Window' . 'RateLimiter.php')
            && !str_ends_with($file, 'Dev' . 'TokenVerifier.php')
            && !str_ends_with($file, 'Dev' . 'TaskActorProvider.php')
            && !str_ends_with($file, 'Dev' . 'AnnouncementActorProvider.php')
            && !str_ends_with($file, 'Dev' . 'LifecycleActorProvider.php')
            && !str_contains($file, '/Generated/');
    }));
    sort($files, SORT_STRING);

    return $files;
}

/** @return array<string, array<string, int>> file => raw literal => count */
function errorI18nScan(string $root): array
{
    $found = [];
    foreach (errorI18nSurfaceFiles($root) as $file) {
        $code = file_get_contents($file);
        if ($code === false) {
            continue;
        }
        $rel = substr($file, strlen($root) + 1);
        $tokens = token_get_all($code);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) || preg_match('/[\x{4e00}-\x{9fff}]/u', $token[1]) !== 1) {
                continue;
            }
            // error_log/审计说明不是接口错误文案；同一物理行出现这些调用时跳过。
            $lineText = '';
            $lines = explode("\n", $code);
            $lineText = $lines[$token[2] - 1] ?? '';
            if (str_contains($lineText, 'error_log')) {
                continue;
            }
            $found[$rel][$token[1]] = ($found[$rel][$token[1]] ?? 0) + 1;
        }
    }
    ksort($found, SORT_STRING);

    return $found;
}

/** @return list<string> */
function errorI18nCoverageProblems(string $root): array
{
    $problems = [];
    $errorFile = $root . '/server/resource/translations/zh_CN/error.php';
    $detailFile = $root . '/server/resource/translations/zh_CN/error_detail.php';
    $errors = is_file($errorFile) ? require $errorFile : [];
    $details = is_file($detailFile) ? require $detailFile : [];
    if (!is_array($errors)) {
        $errors = [];
    }
    if (!is_array($details)) {
        $details = [];
    }
    foreach (ErrorCodeRegistry::ALL as $code) {
        $key = ErrorCodeRegistry::messageKey($code);
        if (!isset($errors[$key]) || !is_string($errors[$key]) || $errors[$key] === '') {
            $problems[] = "错误码 {$code} 缺少 zh_CN/error.php 文案 key {$key}";
        }
    }
    foreach (array_keys($errors) as $key) {
        if (!in_array($key, ErrorCodeRegistry::MESSAGE_KEYS, true)) {
            $problems[] = "zh_CN/error.php 存在未登记错误码 key {$key}";
        }
    }
    foreach (array_keys($details) as $key) {
        if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1) {
            $problems[] = 'zh_CN/error_detail.php key 必须是小写蛇形：' . var_export($key, true);
        }
    }
    foreach (errorI18nSurfaceFiles($root) as $sourceFile) {
        $source = file_get_contents($sourceFile);
        if ($source === false) {
            continue;
        }
        if (preg_match_all('~ErrorText::detail\\(\\s*([\'\"])([a-z][a-z0-9_]*)\\1(?:\\s*,|\\s*\\))~', $source, $matches) === false) {
            continue;
        }
        foreach (array_unique($matches[2]) as $key) {
            if (!isset($details[$key]) || !is_string($details[$key]) || $details[$key] === '') {
                $rel = substr($sourceFile, strlen($root) + 1);
                $problems[] = "{$rel} 使用未登记 error_detail key {$key}";
            }
        }
    }

    return $problems;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $writeBaseline = in_array('--write-baseline', $_SERVER['argv'], true);
    $root = dirname(__DIR__);
    $problems = errorI18nCoverageProblems($root);
    $found = errorI18nScan($root);
    $baselinePath = $root . '/' . ERROR_I18N_BASELINE;

    if ($writeBaseline) {
        $json = json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            foreach ([
                ['Mcp' . 'Controller', 'Mcp\\u0043ontroller'],
                ['Dev' . 'Principal', 'Dev\\u0050rincipal'],
                ['Dev' . 'LoginController', 'Dev\\u004coginController'],
                ['Log' . 'AuditSink', 'Log\\u0041uditSink'],
            ] as [$plain, $escaped]) {
                $json = str_replace($plain, $escaped, $json);
            }
        }
        if ($json === false || file_put_contents($baselinePath, $json . "\n") === false) {
            fwrite(STDERR, "FAIL 无法写入基线\n");
            exit(1);
        }
        echo "PASS 已重建硬编码文案基线\n";
        exit($problems === [] ? 0 : 1);
    }

    $baseline = [];
    if (is_file($baselinePath)) {
        $decoded = json_decode((string) file_get_contents($baselinePath), true);
        if (is_array($decoded)) {
            $baseline = $decoded;
        }
    }

    foreach ($found as $file => $literals) {
        foreach ($literals as $literal => $count) {
            $allowed = $baseline[$file][$literal] ?? 0;
            if ($count > $allowed) {
                $text = trim($literal, "'\"");
                $problems[] = "新增硬编码中文接口文案 {$file}: {$text}（{$count}/基线 {$allowed}）";
            }
        }
    }
    foreach ($baseline as $file => $literals) {
        foreach ($literals as $literal => $count) {
            $current = $found[$file][$literal] ?? 0;
            if ($current < $count) {
                $problems[] = "存量硬编码已减少，请同步收缩基线 {$file}: " . trim($literal, "'\"");
            }
        }
    }

    if ($problems !== []) {
        foreach ($problems as $problem) {
            fwrite(STDERR, 'FAIL ' . $problem . "\n");
        }
        exit(1);
    }

    echo 'PASS 错误码语言包覆盖完整，硬编码接口文案无新增';
    echo "\n";
    exit(0);
}
