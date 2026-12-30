#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 生产发行制品检查器（S11）。
//   php tools/check-release-artifact.php --artifact=<目录|tar|tar.gz|zip> [--json]
//       [--strip-manifest=tools/dev-only-paths.txt] [--release-manifest=FILE]
// 任一应剔除文件、开发 MCP、真实密钥、测试夹具或目录结构缺口残留，即 exit 1。

const RELEASE_SCAN_MAX_BYTES = 64_000_000;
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
    'mcp:' . 'dev',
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
    // 发行包内的装配目录按生产口径只读；检查临时副本必须先恢复属主写权限，
    // 否则递归删除会在第一层只读目录处中断。
    @chmod($path, 0700);
    $permissionIterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($permissionIterator as $item) {
        if ($item instanceof SplFileInfo && $item->isDir() && !is_link($item->getPathname())) {
            @chmod($item->getPathname(), 0700);
        }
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
        if (!$item->isFile() && !$item->isLink()) {
            continue;
        }
        $path = str_replace('\\', '/', $item->getPathname());
        $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        $files[] = $rel;
    }
    sort($files);
    return $files;
}

/**
 * 读取需要内容扫描的文件；任何不可读、非常规文件或超限都形成违例，绝不静默跳过。
 *
 * @param list<array<string,mixed>> $violations
 */
function releaseReadScannableFile(string $root, string $rel, array &$violations, string $check): ?string
{
    $full = $root . '/' . $rel;
    if (is_link($full)) {
        return null; // 软链接由发行边界检查统一判定，内部链接不重复扫描目标
    }
    if (!is_file($full)) {
        releaseAdd($violations, 'RELEASE_FILE_UNREADABLE', $check, '发行包条目不可读或不是普通文件', $rel);
        return null;
    }
    $size = filesize($full);
    if ($size === false) {
        releaseAdd($violations, 'RELEASE_FILE_UNREADABLE', $check, '发行包文件大小读取失败', $rel);
        return null;
    }
    if ($size > RELEASE_SCAN_MAX_BYTES) {
        releaseAdd($violations, 'RELEASE_FILE_SCAN_LIMIT_EXCEEDED', $check, '发行包文件超过 64MB 扫描上限，禁止静默跳过', $rel);
        return null;
    }
    $content = file_get_contents($full);
    if (!is_string($content)) {
        releaseAdd($violations, 'RELEASE_FILE_UNREADABLE', $check, '发行包文件读取失败', $rel);
        return null;
    }
    return $content;
}

/**
 * 解包 tar/zip；目录原样返回。返回数组第二项是需要清理的临时目录。
 * @return array{0:string,1:?string}
 */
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
            if (!$zip->extractTo($scratchDir)) {
                $zip->close();
                throw new RuntimeException("zip 包解包失败：{$artifact}");
            }
            $zip->close();
        } elseif (str_ends_with($lower, '.tar') || str_ends_with($lower, '.tar.gz') || str_ends_with($lower, '.tgz')) {
            // PharData 会按归档权限立即落地只读目录，导致目录内后续文件无法解出。
            // 门禁只需要读取内容，不解出生产权限；由 tar 按当前 umask 建立可写临时树。
            $command = 'tar --no-same-owner --no-same-permissions -xf '
                . escapeshellarg($artifact) . ' -C ' . escapeshellarg($scratchDir) . ' 2>&1';
            exec($command, $output, $code);
            if ($code !== 0) {
                throw new RuntimeException('tar 包解包失败：' . implode("\n", $output));
            }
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

/**
 * @param list<array<string,mixed>> $violations
 * @return array{rm:list<string>,strip:list<string>}
 */
function releaseParseStripManifest(string $file, array &$violations): array
{
    $result = ['rm' => [], 'strip' => []];
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines) || $lines === []) {
        releaseAdd($violations, 'RELEASE_STRIP_MANIFEST_INVALID', 'release_manifest', 'strip manifest 不可读或为空', $file);
        return $result;
    }
    foreach ($lines as $index => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('/^(rm|strip)\s+(\S+)\s*$/', $line, $match) === 1) {
            $result[$match[1]][] = $match[2];
            continue;
        }
        releaseAdd($violations, 'RELEASE_STRIP_MANIFEST_INVALID', 'release_manifest', 'strip manifest 含无法识别的行：' . $line, $file, $index + 1);
    }
    if ($result['rm'] === [] && $result['strip'] === []) {
        releaseAdd($violations, 'RELEASE_STRIP_MANIFEST_INVALID', 'release_manifest', 'strip manifest 没有任何 rm/strip 条目', $file);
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

/** 生产启动守卫、制品路由校验与说明文档按既有 dev 链门禁口径允许提到被禁止的开发符号；到期日后自动失效。 */
const RELEASE_DEV_SCAN_WHITELIST = [
    // 生产启动自检必须引用开发标记类名判断残留。
    'server/plugin/sandadmin/src/Bootstrap/ProductionDebugGuard.php' => '2027-06-30',
    // 制品安装前路由校验器必须随包发布，并列举被禁开发路由。
    'tools/check-production-routes.php' => '2027-06-30',
    // 以下为发版说明、契约说明或构建配置里的文字性引用。
    'RELEASE-NOTES-0.2.4.md' => '2027-06-30',
    'RELEASE-CHECKLIST.md' => '2027-06-30',
    'admin-web/README.md' => '2027-06-30',
    'tools/typephp-盘点.md' => '2027-06-30',
    'tools/contract-盘点.md' => '2027-06-30',
    'tools/contract-设计.md' => '2027-06-30',
    'contract/api-conventions.md' => '2027-06-30',
    'server/plugin/sandadmin/contract/kernel-api-surface.json' => '2027-06-30',
    'admin-web/vite.config.ts' => '2027-06-30',
    'admin-web/eslint.config.js' => '2027-06-30',
];

function releaseExemptionDateValid(string $date): bool
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
        return false;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $date));

    return checkdate($month, $day, $year);
}

function releaseDevScanWhitelisted(string $rel, ?string $today = null): bool
{
    $today ??= gmdate('Y-m-d');
    foreach (RELEASE_DEV_SCAN_WHITELIST as $path => $expires) {
        if (!releaseExemptionDateValid($expires) || $expires < $today) {
            continue;
        }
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

function releaseIsSecretPlaceholder(string $value): bool
{
    $normalized = strtolower(trim($value));
    if ($normalized === '' || str_contains($normalized, '<') || str_contains($normalized, '{{')) {
        return true;
    }
    return preg_match('/^(?:change[-_]?me|changeme|password|secret|example|test|null|none|x+|\*+|your[-_a-z0-9]*|replace[-_a-z0-9]*|todo)$/i', $normalized) === 1;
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
        if (releaseDevScanWhitelisted($rel)) {
            continue;
        }
        $content = releaseReadScannableFile($root, $rel, $violations, 'scan_fail_closed');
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

        $content = releaseReadScannableFile($root, $rel, $violations, 'scan_fail_closed');
        if (!is_string($content)) {
            continue;
        }
        $scanned++;
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('/^\s*APP_DEBUG\s*=\s*(?:true|1)\s*$/i', $line) === 1) {
                releaseAdd($violations, 'RELEASE_APP_DEBUG_ENABLED', 'production_security', '发行包默认开启 APP_DEBUG', $rel, $index + 1);
            }
            if (preg_match('/^\s*(?:APP_KEY|DB_PASSWORD|REDIS_PASSWORD|JWT_SECRET|TOKEN|SECRET)\s*=\s*([^\s#]+)/i', $line, $secretMatch) === 1
                && (str_starts_with($base, '.env') || str_ends_with($rel, '.env'))) {
                $isExampleFile = $base === '.env.example' || str_ends_with($rel, '.env.example');
                if (!$isExampleFile || !releaseIsSecretPlaceholder($secretMatch[1])) {
                    releaseAdd($violations, 'RELEASE_SECRET_VALUE_RESIDUE', 'production_security', '环境文件含疑似真实密钥值', $rel, $index + 1);
                }
            }
        }
    }

    // composer.json 的 require-dev 与 composer.lock 的 packages-dev 是声明，不是载荷；
    // --no-dev 发行包里可以保留这些只读声明。门禁只按 vendor/composer/installed.json
    // 记录的实际安装结果与 vendor/ 真实文件判定开发测试依赖残留。
    $installedFile = $root . '/server/vendor/composer/installed.json';
    if (!is_file($installedFile)) {
        releaseAdd($violations, 'RELEASE_INSTALLED_MANIFEST_MISSING', 'dev_crud_mcp_zero', '发行包缺少 vendor/composer/installed.json，无法证明实际依赖载荷', 'server/vendor/composer/installed.json');
    } else {
        $rawInstalled = file_get_contents($installedFile);
        $installed = is_string($rawInstalled) && trim($rawInstalled) !== '' ? json_decode($rawInstalled, true) : null;
        if (!is_array($installed) || !is_array($installed['packages'] ?? null) || !array_key_exists('dev', $installed)
            || (array_key_exists('dev-package-names', $installed) && !is_array($installed['dev-package-names']))) {
            releaseAdd($violations, 'RELEASE_INSTALLED_MANIFEST_INVALID', 'dev_crud_mcp_zero', 'vendor/composer/installed.json 缺失、非法或缺少 packages/dev 字段', 'server/vendor/composer/installed.json');
        } else {
            if ($installed['dev'] !== false) {
                releaseAdd($violations, 'RELEASE_DEV_COMPOSER_DEPENDENCY', 'dev_crud_mcp_zero', 'vendor/composer/installed.json 标记实际安装了开发依赖', 'server/vendor/composer/installed.json');
            }
            $devNames = [];
            foreach (($installed['dev-package-names'] ?? []) as $devName) {
                if (is_string($devName) && $devName !== '') {
                    $devNames[$devName] = true;
                }
            }
            foreach ($installed['packages'] as $package) {
                if (!is_array($package) || !is_string($package['name'] ?? null)) {
                    releaseAdd($violations, 'RELEASE_INSTALLED_MANIFEST_INVALID', 'dev_crud_mcp_zero', 'vendor/composer/installed.json packages 含非法条目', 'server/vendor/composer/installed.json');
                    continue;
                }
                $name = $package['name'];
                if (isset($devNames[$name]) || releaseDevVendorPackage('server/vendor/' . $name . '/installed')) {
                    releaseAdd($violations, 'RELEASE_DEV_COMPOSER_DEPENDENCY', 'dev_crud_mcp_zero', "实际安装载荷含开发测试依赖 {$name}", 'server/vendor/composer/installed.json');
                }
            }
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
            releaseAdd($violations, 'RELEASE_SYMLINK_UNREADABLE', 'scan_fail_closed', '发行包软链接目标读取失败', $rel);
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
        $manifest = releaseParseStripManifest($stripManifest, $violations);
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
    $rawManifest = file_get_contents($releaseManifest);
    if (!is_string($rawManifest) || trim($rawManifest) === '') {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest 不可读或为空', $releaseManifest);
        return;
    }
    $decoded = json_decode($rawManifest, true);
    if (!is_array($decoded)) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest 不是合法 JSON', $releaseManifest);
        return;
    }

    if (($decoded['format_version'] ?? null) === 1 && ($decoded['manifest_kind'] ?? null) === 'authoritative-release-file-manifest') {
        releaseScanAuthoritativeManifest($root, $files, $releaseManifest, $decoded, $violations);
        return;
    }

    releaseScanLegacyManifest($root, $files, $releaseManifest, $decoded, $violations);
}

function releaseManifestPathInvalid(string $path): bool
{
    return $path === ''
        || str_starts_with($path, '/')
        || str_contains($path, "\0")
        || preg_match('#(?:^|/)\.\.(?:/|$)#', $path) === 1;
}

/** @param list<string> $patterns @param list<string> $files @param list<array<string,mixed>> $violations */
function releaseScanManifestForbidden(array $patterns, array $files, string $releaseManifest, array &$violations): void
{
    foreach ($patterns as $path) {
        if (!is_string($path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest forbidden 条目不是字符串', $releaseManifest);
            continue;
        }
        foreach ($files as $rel) {
            if (releaseGlobMatch($path, $rel)) {
                releaseAdd($violations, 'RELEASE_MANIFEST_FORBIDDEN_RESIDUE', 'release_manifest', "发行清单禁止文件残留：{$path}", $rel);
            }
        }
    }
}

/**
 * 权威发行清单：文件集合必须精确一致，普通文件逐个比对 sha256，
 * 软链接逐个比对目标；未登记新增文件与登记缺失文件都 fail-closed。
 *
 * @param list<string> $files
 * @param array<string,mixed> $decoded
 * @param list<array<string,mixed>> $violations
 */
function releaseScanAuthoritativeManifest(string $root, array $files, string $releaseManifest, array $decoded, array &$violations): void
{
    $manifestFiles = $decoded['files'] ?? null;
    if (!is_array($manifestFiles) || array_is_list($manifestFiles) || $manifestFiles === []) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单缺少非空 files 对象', $releaseManifest);
        return;
    }
    $manifestHashes = [];
    foreach ($manifestFiles as $path => $entry) {
        if (!is_string($path) || releaseManifestPathInvalid($path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单 files 含非法路径', $releaseManifest);
            continue;
        }
        $sha256 = is_array($entry) ? ($entry['sha256'] ?? null) : $entry;
        if (!is_string($sha256) || preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1) {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', "权威发行清单 {$path} 缺少合法 sha256", $releaseManifest);
            continue;
        }
        $manifestHashes[$path] = $sha256;
    }

    $manifestLinks = $decoded['symlinks'] ?? [];
    if (!is_array($manifestLinks) || ($manifestLinks !== [] && array_is_list($manifestLinks))) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单 symlinks 必须是对象', $releaseManifest);
        $manifestLinks = [];
    }

    $devZero = $decoded['dev_crud_mcp_zero'] ?? null;
    $devPaths = is_array($devZero) ? ($devZero['forbidden_paths'] ?? null) : null;
    $devSymbols = is_array($devZero) ? ($devZero['forbidden_symbols'] ?? null) : null;
    if (!is_array($devPaths) || $devPaths === [] || !is_array($devSymbols) || $devSymbols === []) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单缺少开发期 CRUD MCP 零残留校验声明', $releaseManifest);
    } else {
        foreach (array_merge($devPaths, $devSymbols) as $item) {
            if (!is_string($item) || $item === '') {
                releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '开发期 CRUD MCP 零残留校验声明含空条目', $releaseManifest);
                break;
            }
        }
        releaseScanManifestForbidden($devPaths, $files, $releaseManifest, $violations);
    }

    foreach (($decoded['required'] ?? []) as $path) {
        if (!is_string($path) || releaseManifestPathInvalid($path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单 required 条目非法', $releaseManifest);
            continue;
        }
        if (!in_array($path, $files, true) && !is_dir($root . '/' . $path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_REQUIRED_MISSING', 'release_manifest', "发行清单要求文件缺失：{$path}", $path);
        }
    }
    $forbidden = $decoded['forbidden'] ?? [];
    if (is_array($forbidden)) {
        releaseScanManifestForbidden($forbidden, $files, $releaseManifest, $violations);
    } else {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单 forbidden 必须是数组', $releaseManifest);
    }

    $artifactFiles = [];
    $artifactLinks = [];
    foreach ($files as $rel) {
        $full = $root . '/' . $rel;
        if (is_link($full)) {
            $target = readlink($full);
            if (is_string($target)) {
                $artifactLinks[$rel] = $target;
            }
            continue;
        }
        if (is_file($full)) {
            $artifactFiles[$rel] = true;
        }
    }

    foreach ($manifestHashes as $path => $expectedHash) {
        if (!isset($artifactFiles[$path])) {
            releaseAdd($violations, 'RELEASE_MANIFEST_FILE_MISSING', 'release_manifest', "权威发行清单登记文件缺失：{$path}", $path);
            continue;
        }
        $fileHash = hash_file('sha256', $root . '/' . $path);
        if (!is_string($fileHash)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_FILE_UNREADABLE', 'release_manifest', "权威发行清单登记文件不可读：{$path}", $path);
            continue;
        }
        if (strtolower($fileHash) !== strtolower($expectedHash)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_HASH_MISMATCH', 'release_manifest', "权威发行清单 sha256 不符：{$path}", $path);
        }
    }
    foreach (array_keys($artifactFiles) as $path) {
        if (!isset($manifestHashes[$path])) {
            releaseAdd($violations, 'RELEASE_MANIFEST_UNLISTED_FILE', 'release_manifest', "发行包含权威清单未登记文件：{$path}", $path);
        }
    }
    foreach ($manifestLinks as $path => $target) {
        if (!is_string($path) || releaseManifestPathInvalid($path) || !is_string($target) || $target === '') {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', '权威发行清单 symlinks 含非法条目', $releaseManifest);
            continue;
        }
        if (!array_key_exists($path, $artifactLinks)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_FILE_MISSING', 'release_manifest', "权威发行清单登记软链接缺失：{$path}", $path);
        } elseif ($artifactLinks[$path] !== $target) {
            releaseAdd($violations, 'RELEASE_MANIFEST_SYMLINK_MISMATCH', 'release_manifest', "权威发行清单软链接目标不符：{$path}", $path);
        }
    }
    foreach ($artifactLinks as $path => $target) {
        if (!array_key_exists($path, $manifestLinks)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_UNLISTED_FILE', 'release_manifest', "发行包含权威清单未登记软链接：{$path}", $path);
        }
    }
}

/**
 * 旧版 required/forbidden 清单仍用于门禁自测负例；生产发包必须使用权威格式。
 *
 * @param list<string> $files
 * @param array<mixed> $decoded
 * @param list<array<string,mixed>> $violations
 */
function releaseScanLegacyManifest(string $root, array $files, string $releaseManifest, array $decoded, array &$violations): void
{
    $required = [];
    $forbidden = [];
    $hasKnownStructure = false;
    if (array_is_list($decoded)) {
        $required = $decoded;
        $hasKnownStructure = $decoded !== [];
    } else {
        foreach (['required', 'files', 'include'] as $key) {
            if (!array_key_exists($key, $decoded)) {
                continue;
            }
            if (!is_array($decoded[$key])) {
                releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', "release manifest {$key} 必须是数组", $releaseManifest);
                continue;
            }
            $hasKnownStructure = true;
            $required = array_merge($required, array_keys($decoded[$key]) === range(0, count($decoded[$key]) - 1) ? $decoded[$key] : array_keys($decoded[$key]));
        }
        foreach (['forbidden', 'exclude', 'strip'] as $key) {
            if (!array_key_exists($key, $decoded)) {
                continue;
            }
            if (!is_array($decoded[$key])) {
                releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', "release manifest {$key} 必须是数组", $releaseManifest);
                continue;
            }
            $hasKnownStructure = true;
            $forbidden = array_merge($forbidden, array_keys($decoded[$key]) === range(0, count($decoded[$key]) - 1) ? $decoded[$key] : array_keys($decoded[$key]));
        }
    }
    if (!$hasKnownStructure) {
        releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest 缺少 required/files/include/forbidden/exclude/strip 结构', $releaseManifest);
        return;
    }
    $fileSet = array_fill_keys($files, true);
    foreach ($required as $path) {
        if (!is_string($path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_INVALID', 'release_manifest', 'release manifest required 条目不是字符串', $releaseManifest);
            continue;
        }
        if (!isset($fileSet[$path]) && !is_dir($root . '/' . $path)) {
            releaseAdd($violations, 'RELEASE_MANIFEST_REQUIRED_MISSING', 'release_manifest', "发行清单要求文件缺失：{$path}", $path);
        }
    }
    releaseScanManifestForbidden($forbidden, $files, $releaseManifest, $violations);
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

if (PHP_SAPI !== 'cli' || realpath((string) ($_SERVER['argv'][0] ?? '')) !== __FILE__) {
    return;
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
