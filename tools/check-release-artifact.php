#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 生产发行制品检查器（S11）。
//   php tools/check-release-artifact.php --artifact=<目录|tar|tar.gz|zip> [--json]
//       [--strip-manifest=tools/dev-only-paths.txt] [--release-manifest=FILE]
// 任一应剔除文件、开发 MCP、真实密钥、测试夹具或目录结构缺口残留，即 exit 1。

const RELEASE_TEXT_EXTENSIONS = [
    'php', 'phtml', 'ts', 'tsx', 'js', 'jsx', 'vue', 'json', 'yaml', 'yml', 'xml', 'sql', 'md', 'txt', 'env', 'ini', 'css', 'html', 'lock',
];

const RELEASE_DEV_MCP_PATH = 'Infra/Mcp/' . 'Dev';
const RELEASE_DEV_SENTINEL_BEGIN = 'SAND-' . 'DEV-BEGIN';
const RELEASE_DEV_SENTINEL_END = 'SAND-' . 'DEV-END';

const RELEASE_DEV_CONTENT_PATTERNS = [
    RELEASE_DEV_MCP_PATH,
    'Infra\\Mcp\\' . 'Dev',
    'Mcp' . 'Controller',
    'Mcp' . 'Gate',
    'Dev' . 'TokenVerifier',
    'Window' . 'RateLimiter',
    'Log' . 'AuditSink',
    'SAND_MCP_' . 'DEV_TOKEN',
    '/api/admin/' . 'mcp',
    'dev' . '_login',
    'dev' . '-login',
    'Dev' . 'LoginController',
    'Dev' . 'Principal',
    'SAND_' . 'DEV_BUILD',
    RELEASE_DEV_SENTINEL_BEGIN,
    RELEASE_DEV_SENTINEL_END,
    'Dev' . 'Login',
    'dev' . 'Login',
    'dev' . '_crud',
    'crud' . '_mcp',
    'crud' . '-mcp',
    'Crud' . 'Mcp',
];

/** @return array{code:string,check:string,message:string,file:?string,line:?int} */
function releaseViolation(string $code, string $check, string $message, ?string $file = null, ?int $line = null): array
{
    return [
        'code' => $code,
        'check' => $check,
        'message' => $message,
        'file' => $file,
        'line' => $line,
    ];
}

/** @param list<array<string,mixed>> $violations */
function releaseAdd(array &$violations, string $code, string $check, string $message, ?string $file = null, ?int $line = null): void
{
    $violations[] = releaseViolation($code, $check, $message, $file, $line);
}

function releaseDeleteTree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        unlink($path);
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $item->isDir() && !is_link($item->getPathname()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

/** @return list<string> 相对 root 的正斜杠文件路径；符号链接也会作为条目返回。 */
function releaseListFiles(string $root): array
{
    $files = [];
    if (!is_dir($root)) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $path = str_replace('\\', '/', $item->getPathname());
        $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        $files[] = $rel;
    }
    sort($files);
    return $files;
}

function releaseIsTextFile(string $path): bool
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, RELEASE_TEXT_EXTENSIONS, true);
}

/** 解包 tar/zip；目录原样返回。返回数组第二项是需要清理的临时目录。 */
function releaseOpenArtifact(string $artifact): array
{
    if (is_dir($artifact)) {
        return [$artifact, null];
    }
    if (!is_file($artifact)) {
        throw new RuntimeException("artifact 不存在：{$artifact}");
    }
    $scratchDir = sys_get_temp_dir() . '/sand-release-check-' . bin2hex(random_bytes(8));
    mkdir($scratchDir, 0700, true);
    $lower = strtolower($artifact);
    try {
        if (str_ends_with($lower, '.zip')) {
            if (!class_exists('ZipArchive')) {
                throw new RuntimeException('当前 PHP 未启用 zip 扩展，无法检查 zip 包');
            }
            $zip = new ZipArchive();
            if ($zip->open($artifact) !== true) {
                throw new RuntimeException("无法打开 zip 包：{$artifact}");
            }
            $zip->extractTo($scratchDir);
            $zip->close();
        } elseif (str_ends_with($lower, '.tar') || str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz')) {
            $phar = new PharData($artifact);
            $phar->extractTo($scratchDir, null, true);
        } else {
            throw new RuntimeException('artifact 只接受目录、.tar、.tar.gz、.tgz 或 .zip');
        }
    } catch (Throwable $error) {
        releaseDeleteTree($scratchDir);
        throw $error;
    }
    return [$scratchDir, $scratchDir];
}

/** 发行包常带一层顶层目录；定位真正含 server/ 的根。 */
function releaseResolveRoot(string $root): string
{
    if (is_dir($root . '/server')) {
        return $root;
    }
    $entries = array_values(array_filter(scandir($root) ?: [], static fn (string $entry): bool => $entry !== '.' && $entry !== '..'));
    if (count($entries) === 1 && !is_link($root . '/' . $entries[0]) && is_dir($root . '/' . $entries[0] . '/server')) {
        return $root . '/' . $entries[0];
    }
    return $root;
}

/** @return array{rm:list<string>,strip:list<string>} */
function releaseParseStripManifest(string $file): array
{
    $result = ['rm' => [], 'strip' => []];
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^(rm|strip)\s+(\S+)\s*$/', $line, $match) === 1) {
            $result[$match[1]][] = $match[2];
        }
    }
    return $result;
}

function releaseGlobMatch(string $pattern, string $path): bool
{
    if (!str_contains($pattern, '*') && !str_contains($pattern, '?')) {
        return $path === $pattern || str_starts_with($path, rtrim($pattern, '/') . '/');
    }
    $regex = preg_quote($pattern, '#');
    $regex = str_replace('\\*\\*/', '(?:.*/)?', $regex);
    $regex = str_replace('\\*\\*', '.*', $regex);
    $regex = str_replace('\\*', '[^/]*', $regex);
    $regex = str_replace('\\?', '[^/]', $regex);
    return preg_match('#^' . $regex . '$#', $path) === 1;
}

/** 生产启动守卫与说明文档按既有 dev 链门禁口径允许提到被禁止的开发符号。 */
const RELEASE_DEV_SCAN_WHITELIST = [
    'server/plugin/sandadmin/src/Bootstrap/ProductionDebugGuard.php',
    'RELEASE-NOTES-0.2.4.md',
    'RELEASE-CHECKLIST.md',
    'admin-web/README.md',
    'tools/typephp-盘点.md',
    'admin-web/vite.config.ts',
    'admin-web/eslint.config.js',
];

function releaseDevScanWhitelisted(string $rel): bool
{
    foreach (RELEASE_DEV_SCAN_WHITELIST as $path) {
        $prefix = rtrim($path, '/');
        if ($rel === $prefix || str_starts_with($rel, $prefix . '/')) {
            return true;
        }
    }
    return false;
}

function releaseDevVendorPackage(string $rel): bool
{
    if (!str_starts_with($rel, 'server/vendor/')) {
        return false;
    }
    $parts = explode('/', substr($rel, strlen('server/vendor/')));
    if (count($parts) < 2) {
        return false;
    }
    $package = $parts[0] . '/' . $parts[1];
    if (in_array($package, ['phpstan/phpstan', 'deptrac/deptrac', 'mockery/mockery', 'fakerphp/faker'], true)) {
        return true;
    }
    foreach (['phpunit/', 'sebastian/', 'phar-io/', 'theseer/', 'myclabs/'] as $namespace) {
        if (str_starts_with($package, $namespace)) {
            return true;
        }
    }
    return false;
}

function releaseWithinRoot(string $path, string $root): bool
{
    $normalizedPath = rtrim(str_replace('\\', '/', $path), '/');
    $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
    if ($normalizedPath === $normalizedRoot) {
        return true;
    }
    $rootPrefix = $normalizedRoot === '' ? '/' : $normalizedRoot . '/';
    return str_starts_with($normalizedPath, $rootPrefix);
}

/**
 * 扫描开发期 CRUD MCP 与 dev 链残留。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function releaseScanDevMcp(string $root, array $files, array &$violations): int
{
    $scanned = 0;
    foreach ($files as $rel) {
        if (str_contains($rel, RELEASE_DEV_MCP_PATH) || str_contains($rel, 'config/mcp.php')) {
            releaseAdd($violations, 'RELEASE_DEV_MCP_PATH_RESIDUE', 'dev_crud_mcp_zero', '发行包仍含开发期 MCP 文件或配置', $rel);
        }
        if (releaseDevScanWhitelisted($rel) || !releaseIsTextFile($rel)) {
            continue;
        }
        $full = $root . '/' . $rel;
        if (!is_file($full) || is_link($full) || filesize($full) > 5_000_000) {
            continue;
        }
        $content = file_get_contents($full);
        if (!is_string($content)) {
            continue;
        }
        $scanned++;
        foreach (explode("\n", $content) as $index => $line) {
            foreach (RELEASE_DEV_CONTENT_PATTERNS as $pattern) {
                if (str_contains($line, $pattern)) {
                    releaseAdd($violations, 'RELEASE_DEV_MCP_CONTENT_RESIDUE', 'dev_crud_mcp_zero', "发行包内容残留开发/dev MCP 符号 {$pattern}", $rel, $index + 1);
                    continue 2;
                }
            }
            if (preg_match('/dev[-_]?login|dev[-_]?mcp|mcp[-_]?dev/i', $line) === 1) {
                releaseAdd($violations, 'RELEASE_DEV_MCP_CONTENT_RESIDUE', 'dev_crud_mcp_zero', '发行包压缩产物残留开发登录或开发 MCP 复合符号', $rel, $index + 1);
            }
        }
    }
    return $scanned;
}

/**
 * 扫描生产安全配置、测试夹具和缓存垃圾。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function releaseScanProductionSafety(string $root, array $files, array &$violations): int
{
    $scanned = 0;
    foreach ($files as $rel) {
        $base = basename($rel);
        if ($base === '.env' || (str_starts_with($base, '.env.') && $base !== '.env.example')) {
            releaseAdd($violations, 'RELEASE_ENV_SECRET_RESIDUE', 'production_security', '发行包含真实环境文件，可能泄露密钥', $rel);
        }
        if (preg_match('/\.(?:key|pem|p12|pfx)$/i', $base) === 1 || in_array($base, ['id_rsa', 'id_dsa', 'id_ed25519'], true)) {
            releaseAdd($violations, 'RELEASE_SECRET_FILE_RESIDUE', 'production_security', '发行包含私钥或密钥材料', $rel);
        }
        if (preg_match('#(^|/)(tests?|e2e|__tests__|fixtures?)(/|$)#i', $rel) === 1
            || preg_match('/\.(?:test|spec)\.[a-z0-9]+$/i', $base) === 1
            || str_starts_with($base, 'phpunit.xml')) {
            releaseAdd($violations, 'RELEASE_TEST_FIXTURE_RESIDUE', 'production_security', '发行包含测试、夹具或端到端测试文件', $rel);
        }
        if (preg_match('/\.(?:log|tmp)$/i', $base) === 1 || preg_match('#(^|/)output(/|$)#', $rel) === 1) {
            releaseAdd($violations, 'RELEASE_TEMP_ARTIFACT_RESIDUE', 'production_security', '发行包含日志、临时文件或 output 产物', $rel);
        }

        if (!releaseIsTextFile($rel)) {
            continue;
        }
        $full = $root . '/' . $rel;
        if (!is_file($full) || is_link($full) || filesize($full) > 5_000_000) {
            continue;
        }
        $content = file_get_contents($full);
        if (!is_string($content)) {
            continue;
        }
        $scanned++;
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('/^\s*APP_DEBUG\s*=\s*(?:true|1)\s*$/i', $line) === 1) {
                releaseAdd($violations, 'RELEASE_APP_DEBUG_ENABLED', 'production_security', '发行包默认开启 APP_DEBUG', $rel, $index + 1);
            }
            if (preg_match('/^\s*(?:APP_KEY|DB_PASSWORD|REDIS_PASSWORD|JWT_SECRET|TOKEN|SECRET)\s*=\s*[^\s#]+/i', $line) === 1
                && (str_starts_with($base, '.env') || str_ends_with($rel, '.env'))) {
                releaseAdd($violations, 'RELEASE_SECRET_VALUE_RESIDUE', 'production_security', '环境文件含疑似真实密钥值', $rel, $index + 1);
            }
        }
    }

    $composerFile = $root . '/server/composer.json';
    if (is_file($composerFile)) {
        $composer = json_decode((string) file_get_contents($composerFile), true);
        if (is_array($composer) && is_array($composer['require-dev'] ?? null) && $composer['require-dev'] !== []) {
            releaseAdd($violations, 'RELEASE_DEV_COMPOSER_DEPENDENCY', 'dev_crud_mcp_zero', '发行包 server/composer.json 仍暴露 require-dev 开发测试依赖', 'server/composer.json');
        }
    }
    $lockFile = $root . '/server/composer.lock';
    if (is_file($lockFile)) {
        $lock = json_decode((string) file_get_contents($lockFile), true);
        if (is_array($lock) && is_array($lock['packages-dev'] ?? null) && $lock['packages-dev'] !== []) {
            releaseAdd($violations, 'RELEASE_DEV_COMPOSER_LOCK_RESIDUE', 'dev_crud_mcp_zero', '发行包 composer.lock 仍含 packages-dev 开发测试依赖', 'server/composer.lock');
        }
    }
    foreach ($files as $rel) {
        if (releaseDevVendorPackage($rel)) {
            releaseAdd($violations, 'RELEASE_DEV_VENDOR_PACKAGE_RESIDUE', 'dev_crud_mcp_zero', '发行包 vendor 混入开发测试依赖', $rel);
        }
    }
    return $scanned;
}

/**
 * Webman 标准目录、前端构建产物和越界软链接检查。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function releaseScanLayout(string $root, array $files, array &$violations): void
{
    $requiredDirs = [
        'server',
        'server/config',
        'server/plugin/sandadmin',
        'server/plugin/sandadmin/src',
        'server/plugin/sandadmin/config',
    ];
    foreach ($requiredDirs as $dir) {
        if (!is_dir($root . '/' . $dir)) {
            releaseAdd($violations, 'RELEASE_LAYOUT_MISSING', 'webman_layout', "发行包缺少 Webman 标准目录 {$dir}", $dir);
        }
    }
    foreach (['server/start.php', 'server/webman'] as $startEntry) {
        if (!is_file($root . '/' . $startEntry)) {
            releaseAdd($violations, 'RELEASE_START_ENTRY_MISSING', 'webman_layout', "发行包缺少启动入口 {$startEntry}", $startEntry);
        }
    }
    if (!is_file($root . '/server/vendor/autoload.php')) {
        releaseAdd($violations, 'RELEASE_VENDOR_AUTOLOAD_MISSING', 'webman_layout', '发行包缺少 server/vendor/autoload.php，不能开箱运行', 'server/vendor/autoload.php');
    }
    if (!is_file($root . '/admin-web/dist/index.html') && !is_file($root . '/server/public/index.html')) {
        releaseAdd($violations, 'RELEASE_FRONTEND_BUILD_MISSING', 'webman_layout', '发行包缺少 admin-web/dist 或 server/public 前端构建产物', 'admin-web/dist/index.html');
    }

    $resolvedRoot = realpath($root);
    foreach ($files as $rel) {
        $full = $root . '/' . $rel;
        if (!is_link($full) || $resolvedRoot === false) {
            continue;
        }
        $target = readlink($full);
        if (!is_string($target)) {
            continue;
        }
        if (str_starts_with($target, '/')) {
            $resolved = realpath($target);
        } else {
            $resolved = realpath(dirname($full) . '/' . $target);
        }
        if ($resolved === false || !releaseWithinRoot($resolved, $resolvedRoot)) {
            releaseAdd($violations, 'RELEASE_SYMLINK_ESCAPE', 'webman_layout', '发行包软链接越出制品根目录', $rel);
        }
    }
}

/**
 * 剔除清单与发行清单交叉比对。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function releaseScanManifests(string $root, array $files, ?string $stripManifest, ?string $releaseManifest, array &$violations): void
{
    if ($stripManifest !== null) {
        $manifest = releaseParseStripManifest($stripManifest);
        foreach ($files as $rel) {
            foreach ($manifest['rm'] as $pattern) {
                if (releaseGlobMatch($pattern, $rel)) {
                    releaseAdd($violations, 'RELEASE_STRIP_MANIFEST_RESIDUE', 'release_manifest', "剔除清单 rm 条目仍残留：{$pattern}", $rel);
                }
            }
            if (in_array($rel, $manifest['strip'], true)) {
                $content = is_file($root . '/' . $rel) ? file_get_contents($root . '/' . $rel) : false;
                if (is_string($content) && (str_contains($content, RELEASE_DEV_SENTINEL_BEGIN) || str_contains($content, RELEASE_DEV_SENTINEL_END))) {
                    releaseAdd($violations, 'RELEASE_DEV_SENTINEL_RESIDUE', 'release_manifest', 'strip 文件的开发哨兵块未被剔除', $rel);
                }
            }
        }
    }

    if ($releaseManifest === null) {
        return;
    }
    $decoded = json_decode((string) file_get_contents($releaseManifest), true);
    if (!is_array($decoded)) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest 不是合法 JSON', $releaseManifest);
        return;
    }
    $required = [];
    $forbidden = [];
    if (array_is_list($decoded)) {
        $required = $decoded;
    } else {
        foreach (['required', 'files', 'include'] as $key) {
            if (is_array($decoded[$key] ?? null)) {
                $required = array_merge($required, array_keys($decoded[$key]) === range(0, count($decoded[$key]) - 1) ? $decoded[$key] : array_keys($decoded[$key]));
            }
        }
        foreach (['forbidden', 'exclude', 'strip'] as $key) {
            if (is_array($decoded[$key] ?? null)) {
                $forbidden = array_merge($forbidden, array_keys($decoded[$key]) === range(0, count($decoded[$key]) - 1) ? $decoded[$key] : array_keys($decoded[$key]));
            }
        }
    }
    $fileSet = array_fill_keys($files, true);
    foreach ($required as $path) {
        if (!is_string($path)) {
            continue;
        }
        if (!isset($fileSet[$path]) && !is_dir($root . '/' . $path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_REQUIRED_MISSING', 'release_manifest', "发行清单要求文件缺失：{$path}", $path);
        }
    }
    foreach ($forbidden as $path) {
        if (!is_string($path)) {
            continue;
        }
        foreach ($files as $rel) {
            if (releaseGlobMatch($path, $rel)) {
                releaseAdd($violations, 'RELEASE_MANIFEST_FORBIDDEN_RESIDUE', 'release_manifest', "发行清单禁止文件残留：{$path}", $rel);
            }
        }
    }
}

/** @param list<array<string,mixed>> $violations @return array<string,mixed> */
function releaseReport(string $artifact, array $violations, array $stats): array
{
    $byCode = [];
    $byCheck = [];
    foreach ($violations as $violation) {
        $code = (string) $violation['code'];
        $check = (string) $violation['check'];
        $byCode[$code] = ($byCode[$code] ?? 0) + 1;
        $byCheck[$check] = ($byCheck[$check] ?? 0) + 1;
    }
    ksort($byCode);
    ksort($byCheck);
    return [
        'tool' => 'check-release-artifact',
        'artifact' => $artifact,
        'passed' => $violations === [],
        'summary' => [
            'violations' => count($violations),
            'by_code' => $byCode,
            'by_check' => $byCheck,
        ],
        'stats' => $stats,
        'violations' => $violations,
    ];
}

$artifact = null;
$stripManifest = null;
$releaseManifest = null;
$json = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--artifact=')) {
        $artifact = substr($arg, strlen('--artifact='));
    } elseif (str_starts_with($arg, '--strip-manifest=')) {
        $stripManifest = substr($arg, strlen('--strip-manifest='));
    } elseif (str_starts_with($arg, '--release-manifest=')) {
        $releaseManifest = substr($arg, strlen('--release-manifest='));
    } elseif ($arg === '--json') {
        $json = true;
    } else {
        fwrite(STDERR, "用法：php {$argv[0]} --artifact=<目录|tar|zip> [--json] [--strip-manifest=FILE] [--release-manifest=FILE]\n");
        exit(2);
    }
}
if ($artifact === null) {
    fwrite(STDERR, "缺少 --artifact\n");
    exit(2);
}
if ($stripManifest !== null && !is_file($stripManifest)) {
    fwrite(STDERR, "strip manifest 不存在：{$stripManifest}\n");
    exit(2);
}
if ($releaseManifest !== null && !is_file($releaseManifest)) {
    fwrite(STDERR, "release manifest 不存在：{$releaseManifest}\n");
    exit(2);
}

$scratchRoot = null;
$exitCode = 2;
try {
    [$opened, $scratchRoot] = releaseOpenArtifact($artifact);
    $root = releaseResolveRoot($opened);
    $scanBrokenRoot = false;
    if (!is_dir($root . '/server')) {
        $topEntries = array_values(array_filter(scandir($opened) ?: [], static fn (string $entry): bool => $entry !== '.' && $entry !== '..'));
        if (count($topEntries) === 1 && is_link($opened . '/' . $topEntries[0])) {
            $root = $opened;
            $scanBrokenRoot = true;
        }
    }
    if (!is_dir($root . '/server') && !$scanBrokenRoot) {
        fwrite(STDERR, "artifact 中找不到 server/ 发行根：{$artifact}\n");
    } else {
        $files = releaseListFiles($root);
        $violations = [];
        $stats = [
            'files_total' => count($files),
            'dev_mcp_text_files_scanned' => releaseScanDevMcp($root, $files, $violations),
        ];
        $stats['production_text_files_scanned'] = releaseScanProductionSafety($root, $files, $violations);
        releaseScanLayout($root, $files, $violations);
        releaseScanManifests($root, $files, $stripManifest, $releaseManifest, $violations);
        $report = releaseReport($artifact, $violations, $stats);

        if ($json) {
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        } else {
            echo '发行制品检查：' . ($report['passed'] ? 'PASS' : 'FAIL') . "\n";
            echo '扫描文件 ' . count($files) . ' 个，违例 ' . count($violations) . " 条\n";
            foreach (array_slice($violations, 0, 100) as $violation) {
                $where = ($violation['file'] ?? '-') . ($violation['line'] === null ? '' : ':' . $violation['line']);
                echo '[' . $violation['code'] . '] ' . $where . ' ' . $violation['message'] . "\n";
            }
            if (count($violations) > 100) {
                echo '……其余 ' . (count($violations) - 100) . " 条请用 --json 查看\n";
            }
        }
        $exitCode = $violations === [] ? 0 : 1;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");
    $exitCode = 2;
} finally {
    if (is_string($scratchRoot)) {
        releaseDeleteTree($scratchRoot);
    }
}

exit($exitCode);
