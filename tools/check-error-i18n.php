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

    // 只扫描应答面：Application/Http/Module/Task 是接口装配与业务文案；Domain 的异常、
    // 文件与 MCP 回包会跨层传到响应；Infra 只收查询校验、文件上传校验和 MCP 应答。
    // Contract/Build、迁移、运行时与存储内部错误不进入接口错误信封，不纳入本门禁。
    // 对照分支仍是 server/src 旧布局时按旧布局扫描，比较时再统一折到新路径。
    $src = is_dir($root . '/server/plugin/sandadmin/src')
        ? $root . '/server/plugin/sandadmin/src'
        : $root . '/server/src';
    $collect($src . '/Http');
    $collect($src . '/Application');
    $collect($src . '/Module');
    $collect($src . '/Task');
    $collect($src . '/Domain/Exception');
    $collect($src . '/Domain/File');
    $collect($src . '/Domain/Mcp');
    $collect($src . '/Infra/Db/Query');
    $collect($src . '/Infra/Mcp');
    $add($src . '/Infra/File/FinfoMimeSniffer.php');
    $add($src . '/Infra/File/LocalFileStorage.php');
    $add($src . '/Domain/Stream/StreamLimitException.php');
    if (!str_contains($src, '/plugin/sandadmin/')) {
        // 归位前文件上传控制器在宿主薄壳 app/controller；它后来并入 Sandadmin\Http。
        $add($root . '/server/app/controller/FileController.php');
    }

    // 目录/工具目录文案不是接口错误信封；dev 登录是 PR121 收口中的核心登录面，本门禁不混入。
    // TaskCli 只给 server/plugin/sandadmin/bin 的 CLI 装配返回错误，最终写 STDERR，不进接口或 MCP 应答面。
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
            && !str_ends_with($file, 'TaskCli.php')
            && !str_contains($file, '/Generated/');
    }));
    sort($files, SORT_STRING);

    return $files;
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function errorI18nPreviousSignificant(array $tokens, int $index): ?int
{
    for ($i = $index - 1; $i >= 0; $i--) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return $i;
    }

    return null;
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function errorI18nNextSignificant(array $tokens, int $index): ?int
{
    $count = count($tokens);
    for ($i = $index + 1; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return $i;
    }

    return null;
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function isErrorI18nAssignment(array $tokens, int $index): bool
{
    $next = errorI18nNextSignificant($tokens, $index);
    if ($next === null) {
        return false;
    }
    $token = $tokens[$next];

    return $token === '=' || (is_array($token) && $token[0] === T_CONCAT_EQUAL);
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function isAuditRecordCall(array $tokens, int $openIndex): bool
{
    $methodIndex = errorI18nPreviousSignificant($tokens, $openIndex);
    if ($methodIndex === null || !is_array($tokens[$methodIndex]) || $tokens[$methodIndex][0] !== T_STRING) {
        return false;
    }
    if (!str_starts_with(strtolower($tokens[$methodIndex][1]), 'record')) {
        return false;
    }
    $operatorIndex = errorI18nPreviousSignificant($tokens, $methodIndex);
    if ($operatorIndex === null || !is_array($tokens[$operatorIndex]) || $tokens[$operatorIndex][0] !== T_OBJECT_OPERATOR) {
        return false;
    }
    $subjectIndex = errorI18nPreviousSignificant($tokens, $operatorIndex);
    if ($subjectIndex === null || !is_array($tokens[$subjectIndex])) {
        return false;
    }

    return str_contains(strtolower($tokens[$subjectIndex][1]), 'audit');
}

/** @param array{0: int, 1: string, 2: int}|string $token */
function isErrorI18nAmpersand(array|string $token): bool
{
    if ($token === '&') {
        return true;
    }

    return is_array($token) && in_array($token[0], [
        T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG,
        T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG,
    ], true);
}

/**
 * 判定 use function 语句（从其中的 T_FUNCTION 起）是否把 error_log 这个名字
 * 绑定到非全局函数：别名导入 `use function x as error_log` 一律算遮蔽；
 * 无别名时只有导入路径不是全局 error_log 本身才算遮蔽。
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $element
 */
function useElementShadowsLog(array $element, bool $inGroup): bool
{
    $asIndex = null;
    foreach ($element as $index => $token) {
        if (is_array($token) && $token[0] === T_AS) {
            $asIndex = $index;
            break;
        }
    }
    if ($asIndex !== null) {
        $alias = $element[$asIndex + 1] ?? null;

        return is_array($alias) && $alias[0] === T_STRING && strtolower($alias[1]) === 'error_log';
    }

    $name = null;
    foreach ($element as $token) {
        if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $name = $token[1];
        }
    }
    if ($name === null) {
        return false;
    }
    $lower = strtolower($name);
    $segments = explode('\\', $lower);
    if (end($segments) !== 'error_log') {
        return false;
    }
    // 组导入 `use function Foo\{error_log}` 的前缀非空，导入的一定不是全局函数
    if ($inGroup) {
        return true;
    }

    return $lower !== 'error_log' && $lower !== '\\error_log';
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function useImportShadowsLog(array $tokens, int $functionIndex): bool
{
    $count = count($tokens);
    $element = [];
    $depth = 0;
    for ($i = $functionIndex + 1; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token === '{') {
            $element = [];
            $depth++;
            continue;
        }
        if ($token === ',' || $token === '}' || $token === ';') {
            if (useElementShadowsLog($element, $depth > 0)) {
                return true;
            }
            $element = [];
            if ($token === '}') {
                $depth--;
                continue;
            }
            if ($token === ';') {
                return false;
            }
            continue;
        }
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $element[] = $token;
    }

    return false;
}

/**
 * 当前文件是否把非限定的 error_log 这个名字遮蔽成别的函数：
 * 文件内声明了 function [&]error_log，或 use function 导入绑定了 error_log。
 * 存在遮蔽时只有显式全局 \error_log(...) 才是日志调用。
 * 类方法同名声明也按遮蔽计：方向偏保守，宁可多报不漏报接口文案。
 *
 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
 */
function errorI18nLogShadowed(array $tokens): bool
{
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }
        if ($token[0] === T_USE) {
            $afterUse = errorI18nNextSignificant($tokens, $i);
            if ($afterUse !== null && is_array($tokens[$afterUse]) && $tokens[$afterUse][0] === T_FUNCTION
                && useImportShadowsLog($tokens, $afterUse)) {
                return true;
            }
            continue;
        }
        if ($token[0] !== T_FUNCTION) {
            continue;
        }
        // use function 里的 function 是导入关键字，不是声明
        $prev = errorI18nPreviousSignificant($tokens, $i);
        if ($prev !== null && is_array($tokens[$prev]) && $tokens[$prev][0] === T_USE) {
            continue;
        }
        $next = errorI18nNextSignificant($tokens, $i);
        if ($next !== null && isErrorI18nAmpersand($tokens[$next])) {
            $next = errorI18nNextSignificant($tokens, $next);
        }
        if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING
            && strtolower($tokens[$next][1]) === 'error_log') {
            return true;
        }
    }

    return false;
}

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function isErrorLogCall(array $tokens, int $openIndex, bool $errorLogShadowed = false): bool
{
    $calleeIndex = errorI18nPreviousSignificant($tokens, $openIndex);
    if ($calleeIndex === null || !is_array($tokens[$calleeIndex])) {
        return false;
    }
    $calleeType = $tokens[$calleeIndex][0];
    $callee = strtolower($tokens[$calleeIndex][1]);

    if ($calleeType === T_NAME_QUALIFIED) {
        return false;
    }
    if ($calleeType === T_NAME_FULLY_QUALIFIED) {
        if ($callee !== '\\error_log') {
            return false;
        }
    } elseif ($calleeType !== T_STRING || $callee !== 'error_log' || $errorLogShadowed) {
        return false;
    }

    $previousIndex = errorI18nPreviousSignificant($tokens, $calleeIndex);
    if ($previousIndex === null) {
        return true;
    }
    $previous = $tokens[$previousIndex];
    if (isErrorI18nAmpersand($previous)) {
        // function &error_log(...) 是引用返回声明；$ref = &error_log(...) 仍是调用
        $beforeAmpersand = errorI18nPreviousSignificant($tokens, $previousIndex);

        return !($beforeAmpersand !== null && is_array($tokens[$beforeAmpersand]) && $tokens[$beforeAmpersand][0] === T_FUNCTION);
    }
    if (!is_array($previous)) {
        return true;
    }

    return !in_array($previous[0], [
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
        T_FUNCTION,
        T_NEW,
    ], true);
}

const ERROR_I18N_AUDIT = 1;
const ERROR_I18N_LOG = 2;

/** @param array<int, array{0: int, 1: string, 2: int}|string> $tokens */
function errorI18nCallMask(array $tokens, int $openIndex, bool $errorLogShadowed = false): int
{
    $mask = 0;
    if (isAuditRecordCall($tokens, $openIndex)) {
        $mask |= ERROR_I18N_AUDIT;
    }
    if (isErrorLogCall($tokens, $openIndex, $errorLogShadowed)) {
        $mask |= ERROR_I18N_LOG;
    }

    return $mask;
}

/** @param list<int> $parenStack */
function inErrorI18nCall(array $parenStack, int $mask): bool
{
    foreach ($parenStack as $frame) {
        if (($frame & $mask) !== 0) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
 * @return array<string, true>
 */
function auditOnlyVariables(array $tokens, bool $errorLogShadowed = false): array
{
    $parenStack = [];
    $auditVariables = [];
    $outsideVariables = [];
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token === '(') {
            $parenStack[] = errorI18nCallMask($tokens, $i, $errorLogShadowed);
            continue;
        }
        if ($token === ')') {
            array_pop($parenStack);
            continue;
        }
        if (!is_array($token) || $token[0] !== T_VARIABLE) {
            continue;
        }
        if (inErrorI18nCall($parenStack, ERROR_I18N_AUDIT)) {
            $auditVariables[$token[1]] = true;
            continue;
        }
        if (!isErrorI18nAssignment($tokens, $i)) {
            $outsideVariables[$token[1]] = true;
        }
    }

    return array_diff_key($auditVariables, $outsideVariables);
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
        $parenStack = [];
        $errorLogShadowed = errorI18nLogShadowed($tokens);
        $auditOnlyVariables = auditOnlyVariables($tokens, $errorLogShadowed);
        $skippingAuditAssignment = false;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === ';') {
                $skippingAuditAssignment = false;
                continue;
            }
            if ($token === '(') {
                $parenStack[] = errorI18nCallMask($tokens, $i, $errorLogShadowed);
                continue;
            }
            if ($token === ')') {
                array_pop($parenStack);
                continue;
            }
            if (is_array($token) && $token[0] === T_VARIABLE && isset($auditOnlyVariables[$token[1]]) && isErrorI18nAssignment($tokens, $i)) {
                $skippingAuditAssignment = true;
                continue;
            }
            if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) || preg_match('/[\x{4e00}-\x{9fff}]/u', $token[1]) !== 1) {
                continue;
            }
            if ($skippingAuditAssignment || inErrorI18nCall($parenStack, ERROR_I18N_AUDIT) || inErrorI18nCall($parenStack, ERROR_I18N_LOG)) {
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
    $errorFile = $root . '/server/plugin/sandadmin/resource/translations/zh_CN/error.php';
    $detailFile = $root . '/server/plugin/sandadmin/resource/translations/zh_CN/error_detail.php';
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

/** @return array<string, array<string, int>> */
function errorI18nLoadBaseline(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        throw new \InvalidArgumentException("硬编码文案基线不是合法 JSON 对象：{$path}");
    }
    $baseline = [];
    foreach ($decoded as $file => $literals) {
        if (!is_string($file) || $file === '' || !is_array($literals)) {
            throw new \InvalidArgumentException("硬编码文案基线文件结构非法：{$path}");
        }
        foreach ($literals as $literal => $count) {
            if (!is_string($literal) || !is_int($count) || $count < 0) {
                throw new \InvalidArgumentException("硬编码文案基线条目非法：{$path} {$file}");
            }
            $baseline[$file][$literal] = $count;
        }
    }

    return $baseline;
}

/**
 * 2026-12-18 宿主归位路径映射：旧 server/src 与基线键统一折到 plugin/sandadmin/src，
 * 纯搬家不改变硬编码文案存量口径。
 *
 * @param array<string, array<string, int>> $map
 * @return array<string, array<string, int>>
 */
function errorI18nNormalizeMovedPaths(array $map): array
{
    $normalized = [];
    foreach ($map as $file => $literals) {
        if ($file === 'server/app/controller/FileController.php') {
            $file = 'server/plugin/sandadmin/src/Http/FileController.php';
        }
        $file = str_replace('server/src/', 'server/plugin/sandadmin/src/', $file);
        foreach ($literals as $literal => $count) {
            $normalized[$file][$literal] = ($normalized[$file][$literal] ?? 0) + $count;
        }
    }
    ksort($normalized, SORT_STRING);

    return $normalized;
}

/**
 * @param array<string, array<string, int>> $found
 * @param array<string, array<string, int>> $baseline
 * @return list<string>
 */
function errorI18nBaselineExpansions(array $found, array $baseline, string $label): array
{
    $found = errorI18nNormalizeMovedPaths($found);
    $baseline = errorI18nNormalizeMovedPaths($baseline);
    $problems = [];
    foreach ($found as $file => $literals) {
        foreach ($literals as $literal => $count) {
            $allowed = $baseline[$file][$literal] ?? 0;
            if ($count > $allowed) {
                $problems[] = "{$label} {$file}: " . trim($literal, "'\"") . "（{$count}/基线 {$allowed}）";
            }
        }
    }

    return $problems;
}

/** 对照目标分支基线逐文件、逐文案判定候选基线是否放宽。
 *
 * @return list<string>
 */
function errorI18nShrink(string $candidatePath, string $basePath): array
{
    return errorI18nBaselineExpansions(
        errorI18nLoadBaseline($candidatePath),
        errorI18nLoadBaseline($basePath),
        '基线放宽',
    );
}

/**
 * 首次登记时目标分支还没有基线文件：把目标分支源码扫描结果当作
 * 隐式基线，防止同一份提交同时扩大源码硬编码和基线文件。
 *
 * @return list<string>
 */
function errorI18nScanShrink(string $candidateRoot, string $baseRoot): array
{
    return errorI18nBaselineExpansions(
        errorI18nScan($candidateRoot),
        errorI18nScan($baseRoot),
        '相对目标分支新增硬编码中文接口文案',
    );
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $writeBaseline = in_array('--write-baseline', $_SERVER['argv'], true);
    $shrinkAgainst = null;
    $scanShrinkAgainst = null;
    foreach ($_SERVER['argv'] as $index => $arg) {
        if ($arg === '--check-baseline-shrink' && is_string($_SERVER['argv'][$index + 1] ?? null)) {
            $shrinkAgainst = $_SERVER['argv'][$index + 1];
        }
        if ($arg === '--check-scan-shrink' && is_string($_SERVER['argv'][$index + 1] ?? null)) {
            $scanShrinkAgainst = $_SERVER['argv'][$index + 1];
        }
    }
    $root = dirname(__DIR__);
    $problems = errorI18nCoverageProblems($root);
    $found = errorI18nScan($root);
    $baselinePath = $root . '/' . ERROR_I18N_BASELINE;

    if ($shrinkAgainst !== null) {
        $expansions = errorI18nShrink($baselinePath, $shrinkAgainst);
        if ($expansions !== []) {
            foreach ($expansions as $problem) {
                fwrite(STDERR, 'FAIL ' . $problem . "\n");
            }
            exit(1);
        }
        echo "PASS 硬编码文案基线未放宽\n";
        exit(0);
    }

    if ($scanShrinkAgainst !== null) {
        $expansions = errorI18nScanShrink($root, $scanShrinkAgainst);
        if ($expansions !== []) {
            foreach ($expansions as $problem) {
                fwrite(STDERR, 'FAIL ' . $problem . "\n");
            }
            exit(1);
        }
        echo "PASS 相对目标分支无新增硬编码中文接口文案\n";
        exit(0);
    }

    if ($writeBaseline) {
        $expansions = [];
        if (is_file($baselinePath)) {
            $expansions = errorI18nBaselineExpansions($found, errorI18nLoadBaseline($baselinePath), '拒绝扩大基线');
        }
        if ($expansions !== []) {
            foreach (array_merge($problems, $expansions) as $problem) {
                fwrite(STDERR, 'FAIL ' . $problem . "\n");
            }
            exit(1);
        }
        $json = json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($baselinePath, $json . "\n") === false) {
            fwrite(STDERR, "FAIL 无法写入基线\n");
            exit(1);
        }
        echo "PASS 已重建硬编码文案基线\n";
        exit($problems === [] ? 0 : 1);
    }

    $baseline = errorI18nLoadBaseline($baselinePath);
    $problems = array_merge(
        $problems,
        errorI18nBaselineExpansions($found, $baseline, '新增硬编码中文接口文案'),
    );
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
