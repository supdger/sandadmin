#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 插件合规体检：php tools/sand-plugin-check.php <plugin-dir>

function checkUsage(): void
{
    echo "用法：php tools/sand-plugin-check.php <plugin-dir>\n";
}

function addProblem(array &$problems, string $message): void
{
    $problems[] = $message;
}

/** @return list<string> */
function scanFiles(string $root): array
{
    $files = [];
    if (!is_dir($root)) {
        return $files;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isFile()) {
            continue;
        }
        $relative = substr($item->getPathname(), strlen($root) + 1);
        if (str_starts_with($relative, '.git/') || str_starts_with($relative, 'vendor/') || str_starts_with($relative, 'node_modules/')) {
            continue;
        }
        $files[] = $item->getPathname();
    }
    sort($files);

    return $files;
}

function legacyName(): string
{
    return 'sandadmin' . '-artd';
}

function validSemver(string $version): bool
{
    return preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version) === 1;
}

function compareSemver(string $left, string $right): int
{
    $a = array_map('intval', explode('.', $left));
    $b = array_map('intval', explode('.', $right));
    for ($i = 0; $i < 3; $i++) {
        if ($a[$i] !== $b[$i]) {
            return $a[$i] <=> $b[$i];
        }
    }

    return 0;
}

function validRangeText(string $range): bool
{
    $ends = explode(',', $range);
    if (count($ends) !== 2) {
        return false;
    }
    $min = trim($ends[0]);
    $max = trim($ends[1]);
    if (!validSemver($min) || !validSemver($max)) {
        return false;
    }

    return compareSemver($min, $max) <= 0 && explode('.', $min)[0] === explode('.', $max)[0];
}

function pluginStem(string $app): string
{
    $stem = str_starts_with($app, 'sand-') ? substr($app, 5) : $app;

    return str_replace('-', '_', $stem);
}

function validMigrationDirectory(string $directory): bool
{
    return preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#', $directory) === 1;
}

/** @return list<string> */
function migrationDirectories(string $pluginDir): array
{
    $file = $pluginDir . '/manifest.json';
    $raw = is_file($file) ? file_get_contents($file) : false;
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    $directories = [];
    if (is_array($manifest)) {
        $declared = $manifest['migrations']['directories'] ?? null;
        if (is_array($declared)) {
            foreach ($declared as $directory) {
                if (!is_string($directory) || !validMigrationDirectory($directory)) {
                    continue;
                }
                $directories[] = $directory;
            }
        }
    }
    $directories = array_values(array_unique(array_filter($directories, static fn(string $dir): bool => $dir !== '')));

    return $directories === [] ? ['database/migrations'] : $directories;
}

function checkManifest(string $pluginDir, array &$problems): void
{
    $file = $pluginDir . '/manifest.json';
    if (!is_file($file)) {
        addProblem($problems, '缺少 manifest.json');
        return;
    }
    $raw = file_get_contents($file);
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($manifest)) {
        addProblem($problems, 'manifest.json 不是合法 JSON');
        return;
    }

    $app = $manifest['app'] ?? null;
    if (!is_string($app) || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
        addProblem($problems, 'manifest.app 缺失或不是连字符小写标识');
        $app = '';
    }
    $version = $manifest['version'] ?? null;
    if (!is_string($version) || !validSemver($version)) {
        addProblem($problems, 'manifest.version 缺失或不是语义化版本');
    }
    if (($manifest['license'] ?? null) !== 'MIT') {
        addProblem($problems, 'manifest.license 必须是 MIT');
    }

    $min = $manifest['kernel_api_min'] ?? null;
    $max = $manifest['kernel_api_max'] ?? null;
    if (!is_string($min) || !validSemver($min) || !is_string($max) || !validSemver($max)) {
        addProblem($problems, 'kernel_api_min/kernel_api_max 必须是语义化版本');
    } elseif (compareSemver($min, $max) > 0 || explode('.', $min)[0] !== explode('.', $max)[0]) {
        addProblem($problems, 'kernel_api 区间必须 min ≤ max 且不跨主版本');
    } elseif (explode('.', $min)[0] !== '1') {
        addProblem($problems, 'kernel_api 区间必须落在 1.x');
    }

    $databases = $manifest['databases'] ?? null;
    if (!is_array($databases) || $databases === []) {
        addProblem($problems, 'manifest.databases 缺失或为空');
    } else {
        foreach ($databases as $database) {
            if (!in_array($database, ['pgsql', 'mysql'], true)) {
                addProblem($problems, 'manifest.databases 只允许 pgsql/mysql');
            }
        }
    }
    $dbNeeds = $manifest['database_requirements'] ?? null;
    if (is_array($databases) && in_array('mysql', $databases, true)) {
        $mysqlNeed = is_array($dbNeeds) && is_string($dbNeeds['mysql'] ?? null) ? $dbNeeds['mysql'] : '';
        if (preg_match('/>=\s*8\.4(?:\D|$)/', $mysqlNeed) !== 1) {
            addProblem($problems, 'MySQL 支持下限必须明确为 8.4 或更高');
        }
    }

    $requires = $manifest['requires'] ?? null;
    if ($requires !== null) {
        if (!is_array($requires) || $requires === [] || array_is_list($requires)) {
            addProblem($problems, 'manifest.requires 必须是非空对象；无依赖时省略该字段');
        } else {
            foreach ($requires as $dep => $range) {
                if (!is_string($dep) || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $dep) !== 1) {
                    addProblem($problems, 'manifest.requires 的插件标识非法');
                    continue;
                }
                if (!is_string($range) || !validRangeText($range)) {
                    addProblem($problems, 'manifest.requires[' . $dep . '] 区间非法：写法是 "min,max"，min ≤ max 且不跨主版本');
                }
            }
        }
    }

    $stem = is_string($app) && $app !== '' ? pluginStem($app) : '';
    $domain = 'sand_' . $stem . ':';
    $permissions = $manifest['permissions'] ?? null;
    if (!is_array($permissions) || $permissions === []) {
        addProblem($problems, 'manifest.permissions 必须是非空权限码清单');
    } else {
        foreach ($permissions as $permission) {
            if (!is_string($permission) || preg_match('/^[a-z][a-z0-9_]*(:[a-z0-9][a-z0-9_-]*)+$/', $permission) !== 1) {
                addProblem($problems, 'manifest.permissions 含形状非法的权限码');
                continue;
            }
            if ($stem !== '' && !str_starts_with($permission, $domain)) {
                addProblem($problems, '权限码必须使用本插件域：' . $domain . '*');
            }
        }
    }

    $migrations = $manifest['migrations'] ?? null;
    if (!is_array($migrations)) {
        addProblem($problems, 'manifest.migrations 缺失或不是对象');
    } elseif (is_array($databases)) {
        $dirs = $migrations['directories'] ?? null;
        foreach ($databases as $database) {
            if (!is_string($database) || !in_array($database, ['pgsql', 'mysql'], true)) {
                continue;
            }
            $relative = is_array($dirs) && is_string($dirs[$database] ?? null) ? $dirs[$database] : null;
            if ($relative === null) {
                addProblem($problems, '数据库 ' . $database . ' 缺少已声明的迁移目录');
                continue;
            }
            if (!validMigrationDirectory($relative)) {
                addProblem($problems, '数据库 ' . $database . ' 的迁移目录必须是插件内非空相对路径');
                continue;
            }
            if (!is_dir($pluginDir . '/' . $relative)) {
                addProblem($problems, '数据库 ' . $database . ' 缺少已声明的迁移目录');
            }
        }
    }

    $sourceDir = $manifest['source_dir'] ?? null;
    if ($sourceDir !== 'src') {
        addProblem($problems, 'manifest.source_dir 必须是 src');
    }
    $namespace = $manifest['namespace'] ?? null;
    if (!is_string($namespace) || !str_starts_with($namespace, 'plugin\\')) {
        addProblem($problems, 'manifest.namespace 必须是 plugin\\ 开头的 PHP 命名空间');
    }
    $tablePrefix = $manifest['table_prefix'] ?? null;
    if (!is_string($tablePrefix) || preg_match('/^sand_[a-z0-9]+(?:_[a-z0-9]+)*_$/', $tablePrefix) !== 1) {
        addProblem($problems, 'manifest.table_prefix 必须是 sand_<插件词干>_ 形态');
    }

    $licenseFile = $pluginDir . '/LICENSE';
    $licenseText = is_file($licenseFile) ? file_get_contents($licenseFile) : false;
    if (!is_string($licenseText) || !str_contains($licenseText, 'MIT License') || !str_contains($licenseText, 'Permission is hereby granted')) {
        addProblem($problems, 'LICENSE 缺失或不是完整 MIT 文本');
    }
}

function checkStructure(string $pluginDir, array &$problems): void
{
    $required = [
        'README.md',
        'config/app.php',
        'config/route.php',
        'config/route.generated.php',
        'contract/openapi.yaml',
        'src',
        'tests',
    ];
    foreach ($required as $relative) {
        $path = $pluginDir . '/' . $relative;
        if (!file_exists($path)) {
            addProblem($problems, '缺少必需路径：' . $relative);
        }
    }

    foreach (migrationDirectories($pluginDir) as $relativeDir) {
        $migrationDir = $pluginDir . '/' . $relativeDir;
        if (!is_dir($migrationDir)) {
            continue;
        }
        $sqlFiles = glob($migrationDir . '/*.sql') ?: [];
        $upFiles = [];
        foreach ($sqlFiles as $file) {
            if (!str_ends_with($file, '.down.sql')) {
                $upFiles[] = $file;
            }
        }
        if ($upFiles === []) {
            addProblem($problems, $relativeDir . ' 里没有迁移文件');
        }
        foreach ($upFiles as $file) {
            $label = $relativeDir . '/' . basename($file);
            $down = preg_replace('/\.sql$/', '.down.sql', $file);
            if (!is_string($down) || !is_file($down)) {
                addProblem($problems, '迁移缺少同名回退文件：' . $label);
            }
            $sql = file_get_contents($file);
            if (is_string($sql) && preg_match('/sand_system_|GRANT\b|CREATE\s+FUNCTION|COPY\s+.*\bPROGRAM\b|LOAD\s+DATA/i', $sql) === 1) {
                addProblem($problems, '迁移含禁止语句或内核表：' . $label);
            }
        }
    }
}

function checkVendor(string $pluginDir, array &$problems): void
{
    $vendor = $pluginDir . '/vendor';
    if (!is_dir($vendor)) {
        return;
    }
    $installed = $vendor . '/composer/installed.json';
    if (!is_file($installed)) {
        addProblem($problems, 'vendor/ 缺少 Composer installed.json，疑似塞入未发包代码');
        return;
    }
    $raw = file_get_contents($installed);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $packages = [];
    if (is_array($decoded)) {
        $rows = is_array($decoded['packages'] ?? null) ? $decoded['packages'] : $decoded;
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $packages[$row['name']] = true;
            }
        }
    }
    foreach (glob($vendor . '/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $relative = substr($dir, strlen($vendor) + 1);
        if (!isset($packages[$relative])) {
            addProblem($problems, 'vendor/ 含未登记包目录：' . $relative);
        }
    }
}

function checkResidue(string $pluginDir, array &$problems): void
{
    $badNames = ['.DS_Store', 'output', 'node_modules'];
    $badFiles = ['.env', 'install.sql', 'update.sql', 'uninstall.sql'];
    foreach (['output', 'node_modules'] as $badDir) {
        if (file_exists($pluginDir . '/' . $badDir)) {
            addProblem($problems, '存在禁止残留：' . $badDir);
        }
    }
    foreach (scanFiles($pluginDir) as $file) {
        $relative = substr($file, strlen($pluginDir) + 1);
        $base = basename($file);
        foreach ($badNames as $bad) {
            if ($relative === $bad || str_starts_with($relative, $bad . '/')) {
                addProblem($problems, '存在禁止残留：' . $relative);
            }
        }
        if (in_array($base, $badFiles, true) || preg_match('/\.(log|tmp|bak|swp)$/i', $base) === 1) {
            addProblem($problems, '存在临时或旧安装器残留：' . $relative);
        }
        if (str_contains(strtolower($relative), legacyName())) {
            addProblem($problems, '存在 ' . legacyName() . ' 路径残留：' . $relative);
        }
    }
}

function checkContents(string $pluginDir, array &$problems): void
{
    foreach (scanFiles($pluginDir) as $file) {
        $relative = substr($file, strlen($pluginDir) + 1);
        if (str_starts_with($relative, 'vendor/') || str_starts_with($relative, 'node_modules/')) {
            continue;
        }
        $size = filesize($file);
        if (!is_int($size) || $size > 1024 * 1024) {
            continue;
        }
        $content = file_get_contents($file);
        if (!is_string($content)) {
            continue;
        }
        if (str_contains($content, '{{')) {
            addProblem($problems, '模板占位符未替换：' . $relative);
        }
        if (stripos($content, legacyName()) !== false) {
            addProblem($problems, '内容含 ' . legacyName() . ' 残留：' . $relative);
        }
        if (preg_match('#(/Users/|/home/|[A-Za-z]:\\\\|\\.\\./\\.\\./server/|\\.\\./sandadmin/)#', $content) === 1) {
            addProblem($problems, '内容含跨仓硬路径依赖：' . $relative);
        }
    }
}

function lintPhp(string $pluginDir, array &$problems): void
{
    foreach (scanFiles($pluginDir) as $file) {
        if (!str_ends_with($file, '.php') || str_contains($file, '/vendor/')) {
            continue;
        }
        $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1';
        $lines = [];
        $status = 0;
        exec($command, $lines, $status);
        if ($status !== 0) {
            $relative = substr($file, strlen($pluginDir) + 1);
            addProblem($problems, 'PHP 语法错误：' . $relative . '（' . implode(' ', $lines) . '）');
        }
    }
}

$args = $_SERVER['argv'];
array_shift($args);
if (count($args) !== 1 || in_array($args[0], ['--help', '-h'], true)) {
    checkUsage();
    exit(count($args) === 1 ? 0 : 2);
}
$pluginDir = rtrim($args[0], '/');
if ($pluginDir === '' || !is_dir($pluginDir)) {
    checkUsage();
    fwrite(STDERR, "FAIL 插件目录不存在\n");
    exit(2);
}

$problems = [];
checkManifest($pluginDir, $problems);
checkStructure($pluginDir, $problems);
checkVendor($pluginDir, $problems);
checkResidue($pluginDir, $problems);
checkContents($pluginDir, $problems);
lintPhp($pluginDir, $problems);

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, 'FAIL ' . $problem . "\n");
    }
    fwrite(STDERR, 'FAIL 插件合规体检未通过（' . count($problems) . " 项）\n");
    exit(1);
}

echo "PASS 插件合规体检通过\n";
