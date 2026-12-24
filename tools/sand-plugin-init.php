#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x N00 插件脚手架与发行 ZIP 打包器。

require_once dirname(__FILE__) . '/sand-plugin-migration-contract.php';

function spiUsage(): void
{
    echo <<<'TXT'
用法：
  php tools/sand-plugin-init.php --app=sand-demo --name=示例 --db=dual --with-frontend --with-ai --out=<输出目录>
  php tools/sand-plugin-init.php --package=<插件源码目录> --zip=<输出.zip>
  php tools/sand-plugin-init.php sand-demo --dir=<精确输出目录>  # 兼容旧写法

参数：
  --app=<slug>        插件标识，小写字母/数字/连字符
  --name=<显示名>     显示名，缺省由标识推导
  --db=dual|pgsql|mysql  数据库支持，默认 dual
  --with-frontend     生成 plugin-web/<app>/ 最小前端
  --with-ai           生成可选 SandAI 适配声明；不形成 sand-ai 硬依赖
  --out=<目录>        输出目录；末级等于 app 时作为精确插件目录，否则作为父目录
  --zip=<文件>        生成或打包时同步产出发行 ZIP
  --package=<目录>    只打包已有插件源码目录，不重新生成
TXT;
}

function spiFail(string $message, int $code = 1): void
{
    fwrite(STDERR, "FAIL {$message}\n");
    exit($code);
}

/** @return list<string> */
function spiReservedNames(): array
{
    return [
        'system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel', 'plugin', 'plugins',
        'default', 'pgsql', 'mysql', 'public', 'admin', 'api', 'setup', 'health', 'auth',
        'mcp', 'security', 'lifecycle',
    ];
}

function spiPluginStem(string $app): string
{
    $raw = str_starts_with($app, 'sand-') ? substr($app, 5) : $app;

    return str_replace('-', '_', $raw);
}

function spiValidateApp(string $app): void
{
    if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
        spiFail('插件标识只允许小写字母、数字和连字符，例如 sand-demo');
    }
    $stem = spiPluginStem($app);
    $compact = str_replace('-', '', $app);
    foreach (spiReservedNames() as $reserved) {
        if ($app === $reserved || $stem === str_replace('-', '_', $reserved) || $compact === str_replace('-', '', $reserved)) {
            spiFail('插件标识命中宿主保留词：' . $reserved);
        }
    }
    foreach (['sand_system_', 'sand_host_', 'sand_core_', 'sand_kernel_'] as $prefix) {
        if (str_starts_with('sand_' . $stem . '_', $prefix)) {
            spiFail('插件表前缀命中宿主保留前缀：' . $prefix);
        }
    }
    if ($stem === '' || preg_match('/^[a-z][a-z0-9_]*$/', $stem) !== 1) {
        spiFail('插件词干非法，无法生成权限码和表前缀');
    }
    if (strlen('sand_' . $stem . '_record') > 63) {
        spiFail('示例表名超过 PostgreSQL 63 字节上限，请换短一点的插件标识');
    }
}

function spiRemoveTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path) || is_link($path)) {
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
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function spiIsEmptyDir(string $path): bool
{
    if (!is_dir($path)) {
        return false;
    }
    $items = scandir($path);

    return is_array($items) && count(array_diff($items, ['.', '..'])) === 0;
}

function spiReplaceTokens(string $content, array $replaces): string
{
    return strtr($content, $replaces);
}

function spiJsonInner(string $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || strlen($json) < 2) {
        spiFail('JSON 字符串编码失败');
    }

    return substr($json, 1, -1);
}

function spiYamlDoubleQuoted(string $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        spiFail('YAML 字符串编码失败');
    }

    return $json;
}

function spiPhpQuote(string $value): string
{
    return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
}

function spiHtmlText(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function spiCopyTree(string $source, string $target, array $replaces, bool $withAi, bool $withFrontend, string $db): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $relative = substr($item->getPathname(), strlen($source) + 1);
        if (!$withAi && $relative === 'src/AiExtension.php.tpl') {
            continue;
        }
        if (!$withFrontend && str_starts_with($relative, 'plugin-web/')) {
            continue;
        }
        if ($db === 'pgsql' && str_starts_with($relative, 'database/migrations/mysql/')) {
            continue;
        }
        if ($db === 'mysql' && str_starts_with($relative, 'database/migrations/pgsql/')) {
            continue;
        }
        $outName = preg_replace('/\.tpl$/', '', $relative);
        if (!is_string($outName)) {
            spiFail('模板文件名非法：' . $relative);
        }
        $outName = str_replace('__APP__', (string) $replaces['{{PLUGIN_CODE}}'], $outName);
        $outPath = $target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $outName);
        if ($item->isDir()) {
            if (!is_dir($outPath) && !mkdir($outPath, 0755, true) && !is_dir($outPath)) {
                spiFail('无法创建目录：' . $outPath);
            }
            continue;
        }
        if (is_link($item->getPathname())) {
            spiFail('模板不得包含软链接：' . $relative);
        }
        $parent = dirname($outPath);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            spiFail('无法创建目录：' . $parent);
        }
        $content = file_get_contents($item->getPathname());
        if ($content === false) {
            spiFail('无法读取模板：' . $item->getPathname());
        }
        if (file_put_contents($outPath, spiReplaceTokens($content, $replaces)) === false) {
            spiFail('无法写入文件：' . $outPath);
        }
    }
}

/** @return list<array{path:string,full:string}> */
function spiSourceFiles(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $full = $item->getPathname();
        $relative = str_replace('\\', '/', substr($full, strlen($root) + 1));
        if (is_link($full)) {
            spiFail('源码目录含软链接，拒绝打包：' . $relative);
        }
        if (!$item->isFile()) {
            continue;
        }
        if (str_starts_with($relative, '.git/')) {
            continue;
        }
        if (str_starts_with($relative, 'vendor/') || str_starts_with($relative, 'node_modules/') || str_starts_with($relative, 'output/')) {
            spiFail('源码目录含禁止打包路径：' . $relative);
        }
        $base = basename($relative);
        if (in_array($base, ['.env', 'install.sql', 'update.sql', 'uninstall.sql', '.DS_Store'], true) || preg_match('/\.(log|tmp|bak|swp)$/i', $base) === 1) {
            spiFail('源码目录含本地环境或临时文件，拒绝打包：' . $relative);
        }
        $files[] = ['path' => $relative, 'full' => $full];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

    return $files;
}

function spiReadManifestApp(string $sourceDir): string
{
    $raw = file_get_contents($sourceDir . '/manifest.json');
    $manifest = is_string($raw) ? json_decode($raw, true) : null;
    $app = is_array($manifest) ? ($manifest['app'] ?? null) : null;
    if (!is_string($app) || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) !== 1) {
        spiFail('无法从 manifest.json 读取合法 app，拒绝打包');
    }

    return $app;
}

function spiBuildZip(string $sourceDir, string $zipPath): void
{
    if (!class_exists(ZipArchive::class)) {
        spiFail('当前 PHP 缺少 zip 扩展，无法打包');
    }
    $sourceDir = rtrim($sourceDir, '/');
    if (!is_dir($sourceDir)) {
        spiFail('待打包源码目录不存在：' . $sourceDir);
    }
    $app = spiReadManifestApp($sourceDir);
    foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md'] as $rootFile) {
        if (!is_file($sourceDir . '/' . $rootFile)) {
            spiFail('发行包缺少根文件来源：' . $rootFile);
        }
    }
    $rootOnlyFiles = ['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md', '.gitignore'];
    $developmentOnlyPrefixes = ['app/', 'tests/', 'output/'];
    $payloadPrefixes = [
        'src/',
        'contract/',
        'config/',
        'database/migrations/',
        'resource/',
        'plugin-web/' . $app . '/',
    ];
    $sourceFiles = [];
    foreach (spiSourceFiles($sourceDir) as $file) {
        $path = $file['path'];
        if (in_array($path, $rootOnlyFiles, true)) {
            continue;
        }
        $developmentOnly = false;
        foreach ($developmentOnlyPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $developmentOnly = true;
                break;
            }
        }
        if ($developmentOnly) {
            continue;
        }
        $releasePayload = false;
        foreach ($payloadPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $releasePayload = true;
                break;
            }
        }
        if (!$releasePayload) {
            spiFail('源码目录含不属于 D02 发行载荷的路径：' . $path);
        }
        $sourceFiles[] = $file;
    }
    $checker = dirname(__FILE__) . '/sand-plugin-check.php';
    if (is_file($checker)) {
        $checkLines = [];
        $checkStatus = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($checker) . ' --json ' . escapeshellarg($sourceDir) . ' 2>&1', $checkLines, $checkStatus);
        if ($checkStatus !== 0) {
            foreach ($checkLines as $line) {
                fwrite(STDERR, $line . "\n");
            }
            spiFail('源码目录未通过合规体检，保留已有 ZIP 不打包');
        }
    }
    $zipDir = dirname($zipPath);
    if (!is_dir($zipDir) && !mkdir($zipDir, 0755, true) && !is_dir($zipDir)) {
        spiFail('无法创建 ZIP 输出目录：' . $zipDir);
    }
    $temporaryZip = $zipPath . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.zip';
    $zipComplete = false;
    register_shutdown_function(static function () use ($temporaryZip, &$zipComplete): void {
        if (!$zipComplete && is_file($temporaryZip)) {
            unlink($temporaryZip);
        }
    });

    $zip = new ZipArchive();
    if ($zip->open($temporaryZip, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        spiFail('无法创建 ZIP：' . $zipPath);
    }
    $checksums = [];
    $addFile = static function (string $fullPath, string $zipName) use ($zip, &$checksums): void {
        if (!$zip->addFile($fullPath, $zipName)) {
            spiFail('无法写入 ZIP 条目：' . $zipName);
        }
        $hash = hash_file('sha256', $fullPath);
        if (!is_string($hash)) {
            spiFail('无法计算文件摘要：' . $zipName);
        }
        $checksums[$zipName] = $hash;
    };

    foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md'] as $rootFile) {
        $addFile($sourceDir . '/' . $rootFile, $rootFile);
    }
    foreach ($sourceFiles as $file) {
        $zipName = 'plugin/' . $app . '/' . $file['path'];
        $addFile($file['full'], $zipName);
    }
    $checksumJson = json_encode([
        'algorithm' => 'sha256',
        'generated_by' => 'sand-plugin-init',
        'files' => $checksums,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($checksumJson) || !$zip->addFromString('checksums.json', $checksumJson . "\n")) {
        spiFail('无法写入 ZIP 校验清单');
    }
    if (!$zip->close()) {
        spiFail('无法关闭 ZIP：' . $zipPath);
    }
    if (is_file($checker)) {
        $zipCheckLines = [];
        $zipCheckStatus = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($checker) . ' --json ' . escapeshellarg($temporaryZip) . ' 2>&1', $zipCheckLines, $zipCheckStatus);
        if ($zipCheckStatus !== 0) {
            foreach ($zipCheckLines as $line) {
                fwrite(STDERR, $line . "\n");
            }
            spiFail('新 ZIP 未通过发行校验，保留已有 ZIP 不发布');
        }
    }
    if (!rename($temporaryZip, $zipPath)) {
        spiFail('无法替换已有 ZIP：' . $zipPath);
    }
    $zipComplete = true;
}

$args = $_SERVER['argv'];
array_shift($args);
$app = null;
$name = null;
$db = 'dual';
$withFrontend = false;
$withAi = false;
$out = null;
$exactDir = null;
$zipPath = null;
$packageDir = null;
foreach ($args as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        spiUsage();
        exit(0);
    }
    if ($arg === '--with-frontend') {
        $withFrontend = true;
    } elseif ($arg === '--with-ai') {
        $withAi = true;
    } elseif (str_starts_with($arg, '--app=')) {
        $app = substr($arg, 6);
    } elseif (str_starts_with($arg, '--name=')) {
        $name = substr($arg, 7);
    } elseif (str_starts_with($arg, '--db=')) {
        $db = substr($arg, 5);
    } elseif (str_starts_with($arg, '--out=')) {
        $out = substr($arg, 6);
    } elseif (str_starts_with($arg, '--dir=')) {
        $exactDir = substr($arg, 6);
    } elseif (str_starts_with($arg, '--zip=')) {
        $zipPath = substr($arg, 6);
    } elseif (str_starts_with($arg, '--package=')) {
        $packageDir = substr($arg, 10);
    } elseif ($app === null && !str_starts_with($arg, '-')) {
        $app = $arg;
    } else {
        spiUsage();
        spiFail('无法识别参数：' . $arg, 2);
    }
}

if ($packageDir !== null) {
    if ($zipPath === null || $zipPath === '') {
        spiFail('--package 必须同时提供 --zip', 2);
    }
    spiBuildZip($packageDir, $zipPath);
    echo "PASS 发行 ZIP 已生成：{$zipPath}\n";
    exit(0);
}

if (!is_string($app) || $app === '') {
    spiUsage();
    spiFail('缺少 --app 插件标识', 2);
}
spiValidateApp($app);
if (!in_array($db, ['dual', 'pgsql', 'mysql'], true)) {
    spiFail('--db 只接受 dual、pgsql 或 mysql', 2);
}

$stem = spiPluginStem($app);
$compact = str_replace('-', '', $app);
$namespaceStem = $compact;
$namespace = 'plugin\\' . $namespaceStem . '\\src';
$camelStem = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $stem)));
$title = is_string($name) && trim($name) !== '' ? trim($name) : trim(ucwords(str_replace('-', ' ', $app)));
if (preg_match('/[\x00-\x1f\x7f]/', $title) === 1) {
    spiFail('插件显示名不得包含控制字符');
}
$databases = $db === 'dual' ? ['pgsql', 'mysql'] : [$db];
$dbJson = json_encode($databases, JSON_UNESCAPED_SLASHES);
if (!is_string($dbJson)) {
    spiFail('数据库声明编码失败');
}
$databaseRequirements = [];
$migrationDirectories = [];
foreach ($databases as $driver) {
    $databaseRequirements[$driver] = [
        'min_version' => $driver === 'pgsql' ? '15' : '8.4',
        'extensions' => ['required' => [], 'optional' => []],
    ];
    $migrationDirectories[$driver] = 'database/migrations/' . $driver;
}
$renderIndented = static function (array $value, int $indent): string {
    $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        spiFail('JSON 编码失败');
    }
    $pad = str_repeat(' ', $indent);
    $lines = explode("\n", $json);
    foreach ($lines as $index => $line) {
        if ($index > 0) {
            $lines[$index] = $pad . $line;
        }
    }

    return implode("\n", $lines);
};

$permission = 'sand_' . $stem . ':record:read';
$tableName = 'sand_' . $stem . '_record';
$errorPrefix = 'SAND_' . strtoupper($stem);
$contentHash = hash('sha256', $app . '|php>=8.4|sandadmin-plugin-empty-lock');
$uuidBytes = random_bytes(16);
$uuidBytes[6] = chr((ord($uuidBytes[6]) & 0x0f) | 0x40);
$uuidBytes[8] = chr((ord($uuidBytes[8]) & 0x3f) | 0x80);
$sbomUuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($uuidBytes), 4));
$frontendSection = '';
$menuSection = '';
if ($withFrontend) {
    $frontendSection = ",\n  \"frontend\": {\n    \"entry\": \"plugin-web/{$app}\",\n    \"route_prefix\": \"/plugin/{$app}\"\n  }";
    $titleJson = spiJsonInner($title);
    $menuSection = ",\n  \"menus\": [\n    {\n      \"key\": \"home\",\n      \"path\": \"/plugin/{$app}\",\n      \"title\": \"{$titleJson}\",\n      \"icon\": \"apps\",\n      \"permission\": \"{$permission}\",\n      \"sort\": 100\n    }\n  ]";
}
$aiSection = '';
if ($withAi) {
    $aiSection = ",\n  \"ai\": {\n    \"optional\": true,\n    \"extension\": \"src/AiExtension.php\",\n    \"capabilities\": [\"tools\", \"agents\", \"knowledge_scopes\"]\n  }";
}
$requiresSection = '';

if ($exactDir !== null && $exactDir !== '') {
    $target = rtrim($exactDir, '/');
} elseif ($out !== null && $out !== '') {
    $cleanOut = rtrim($out, '/');
    $target = basename($cleanOut) === $app ? $cleanOut : $cleanOut . '/' . $app;
} else {
    $target = dirname(__DIR__) . '/server/plugin/' . $app;
}
if ($target === '') {
    spiFail('输出目录不能为空');
}
if (file_exists($target) && !is_dir($target)) {
    spiFail('输出位置已存在且不是目录：' . $target);
}
if (is_dir($target) && !spiIsEmptyDir($target)) {
    spiFail('输出目录非空，为避免覆盖已停止：' . $target);
}
$targetExisted = is_dir($target);
if (!$targetExisted && !mkdir($target, 0755, true) && !is_dir($target)) {
    spiFail('无法创建输出目录：' . $target);
}

$replaces = [
    '{{PLUGIN_CODE}}' => $app,
    '{{PLUGIN_STEM}}' => $stem,
    '{{PLUGIN_TITLE}}' => $title,
    '{{PLUGIN_TITLE_JSON}}' => spiJsonInner($title),
    '{{PLUGIN_TITLE_PHP}}' => spiPhpQuote($title),
    '{{PLUGIN_TITLE_HTML}}' => spiHtmlText($title),
    '{{PLUGIN_TITLE_YAML}}' => spiYamlDoubleQuoted($title),
    '{{PLUGIN_OPENAPI_TITLE_YAML}}' => spiYamlDoubleQuoted($title . '插件'),
    '{{PLUGIN_OPENAPI_DESCRIPTION_YAML}}' => spiYamlDoubleQuoted($title . '的 SandAdmin 1.x N00 插件契约片段。'),
    '{{NAMESPACE}}' => $namespace,
    '{{NAMESPACE_JSON}}' => str_replace('\\', '\\\\', $namespace),
    '{{NAMESPACE_STEM}}' => $namespaceStem,
    '{{CAMEL_STEM}}' => $camelStem,
    '{{PERMISSION}}' => $permission,
    '{{ERROR_PREFIX}}' => $errorPrefix,
    '{{TABLE_NAME}}' => $tableName,
    '{{CONTENT_HASH}}' => $contentHash,
    '{{SBOM_UUID}}' => $sbomUuid,
    '{{DATABASES_JSON}}' => $dbJson,
    '{{DATABASE_REQUIREMENTS_JSON}}' => $renderIndented($databaseRequirements, 2),
    '{{MIGRATION_DIRECTORIES_JSON}}' => $renderIndented($migrationDirectories, 4),
    '{{FRONTEND_SECTION}}' => $frontendSection,
    '{{MENU_SECTION}}' => $menuSection,
    '{{AI_SECTION}}' => $aiSection,
    '{{REQUIRES_SECTION}}' => $requiresSection,
];

spiCopyTree(dirname(__FILE__) . '/plugin-templates', $target, $replaces, $withAi, $withFrontend, $db);

$migrationProblems = [];
foreach ($databases as $driver) {
    $migrationProblems = array_merge($migrationProblems, spmcWriteExampleContract(
        $target . '/database/migrations/' . $driver,
        $app,
        $tableName,
        $driver === 'pgsql' ? 'postgres' : 'mysql',
    ));
}
if ($migrationProblems !== []) {
    foreach ($migrationProblems as $problem) {
        fwrite(STDERR, $problem . "\n");
    }
    if (!$targetExisted) {
        spiRemoveTree($target);
    }
    spiFail('迁移结构清单生成或复核失败，已撤回本次生成');
}

$checkCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__FILE__) . '/sand-plugin-check.php') . ' --json ' . escapeshellarg($target) . ' 2>&1';
$checkLines = [];
$checkStatus = 0;
exec($checkCommand, $checkLines, $checkStatus);
if ($checkStatus !== 0) {
    foreach ($checkLines as $line) {
        fwrite(STDERR, $line . "\n");
    }
    if (!$targetExisted) {
        spiRemoveTree($target);
    }
    spiFail('生成结果未通过合规体检，已撤回本次生成');
}

$repoRoot = dirname(__DIR__);
$resolvedTarget = realpath($target);
$resolvedPluginRoot = realpath($repoRoot . '/server/plugin');
$targetPath = is_string($resolvedTarget) ? str_replace('\\', '/', $resolvedTarget) : '';
$pluginRootPath = is_string($resolvedPluginRoot) ? str_replace('\\', '/', $resolvedPluginRoot) : '';
$inHost = $targetPath !== '' && $pluginRootPath !== '' && str_starts_with($targetPath, $pluginRootPath . '/');
if ($inHost) {
    if (!is_file($repoRoot . '/server/vendor/autoload.php')) {
        spiFail('生成到宿主前需要先安装后端依赖：cd server && composer install');
    }
    $buildLines = [];
    $buildStatus = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repoRoot . '/tools/contract-build') . ' 2>&1', $buildLines, $buildStatus);
    if ($buildStatus !== 0) {
        foreach ($buildLines as $line) {
            fwrite(STDERR, $line . "\n");
        }
        spiRemoveTree($target);
        spiFail('契约产物重建失败，已撤回刚生成的插件，避免宿主启动被卡住');
    }
    echo "PASS 契约产物已随新插件重建\n";
}

if ($zipPath !== null && $zipPath !== '') {
    spiBuildZip($target, $zipPath);
    echo "PASS 发行 ZIP 已生成：{$zipPath}\n";
}

echo "PASS 插件骨架已生成：{$target}\n";
echo "下一步：php tools/sand-plugin-check.php {$target}\n";
if ($withAi) {
    echo "已包含可选 SandAI 适配声明：src/AiExtension.php（未安装 sand-ai 也可加载）\n";
}
