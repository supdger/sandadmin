#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 标准 Webman 应用插件骨架生成器。
// 用法：php tools/sand-plugin-init.php <plugin-code> [--with-ai] [--dir=<output>]

function pluginUsage(): void
{
    echo "用法：php tools/sand-plugin-init.php <plugin-code> [--with-ai] [--dir=<output>]\n";
    echo "示例：php tools/sand-plugin-init.php sand-demo --with-ai\n";
}

function pluginFail(string $message): void
{
    fwrite(STDERR, "FAIL {$message}\n");
    exit(1);
}

function isEmptyDir(string $path): bool
{
    if (!is_dir($path)) {
        return false;
    }
    $items = scandir($path);
    if ($items === false) {
        return false;
    }

    return count(array_diff($items, ['.', '..'])) === 0;
}

function replaceTokens(string $content, array $replaces): string
{
    return strtr($content, $replaces);
}

function removeTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path)) {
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
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function copyTree(string $source, string $target, array $replaces, bool $withAi): void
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
        if (!$withAi && in_array($relative, ['src/AiExtension.php.tpl', 'src/RecordSearchTool.php.tpl', 'config/ai.php.tpl'], true)) {
            continue;
        }
        $outName = preg_replace('/\.tpl$/', '', $relative);
        if (!is_string($outName)) {
            pluginFail('模板文件名非法：' . $relative);
        }
        $outPath = $target . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $outName);
        if ($item->isDir()) {
            if (!is_dir($outPath) && !mkdir($outPath, 0755, true) && !is_dir($outPath)) {
                pluginFail('无法创建目录：' . $outPath);
            }
            continue;
        }
        $parent = dirname($outPath);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            pluginFail('无法创建目录：' . $parent);
        }
        $content = file_get_contents($item->getPathname());
        if ($content === false) {
            pluginFail('无法读取模板：' . $item->getPathname());
        }
        if (file_put_contents($outPath, replaceTokens($content, $replaces)) === false) {
            pluginFail('无法写入文件：' . $outPath);
        }
    }
}

$args = $_SERVER['argv'];
array_shift($args);
$code = null;
$withAi = false;
$outputDir = null;
foreach ($args as $arg) {
    if ($arg === '--with-ai') {
        $withAi = true;
    } elseif (str_starts_with($arg, '--dir=')) {
        $outputDir = substr($arg, 6);
    } elseif ($arg === '--help' || $arg === '-h') {
        pluginUsage();
        exit(0);
    } elseif ($code === null && !str_starts_with($arg, '-')) {
        $code = $arg;
    } else {
        pluginUsage();
        pluginFail('无法识别参数：' . $arg);
    }
}

if ($code === null) {
    pluginUsage();
    pluginFail('缺少插件标识');
}
if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $code) !== 1) {
    pluginFail('插件标识只允许小写字母、数字和连字符，例如 sand-demo');
}

$rawStem = str_starts_with($code, 'sand-') ? substr($code, 5) : $code;
$pluginStem = str_replace('-', '_', $rawStem);
if ($pluginStem === '' || preg_match('/^[a-z][a-z0-9_]*$/', $pluginStem) !== 1) {
    pluginFail('插件词干非法，无法生成权限码和表前缀');
}
$namespaceStem = str_replace('-', '', $code);
$tableName = 'sand_' . $pluginStem . '_record';
if (strlen($tableName) > 63) {
    pluginFail('示例表名超过 PostgreSQL 63 字节上限，请换短一点的插件标识');
}
$permission = 'sand_' . $pluginStem . ':record:read';
if ($withAi && strlen('sand_' . $pluginStem) > 32) {
    pluginFail('带 SandAI 的插件词干过长：归一后的插件域不能超过 32 字符，请换短一点的插件标识');
}
$errorPrefix = 'SAND_' . strtoupper($pluginStem);
$namespace = 'plugin\\' . $namespaceStem . '\\src';
$camelStem = str_replace(' ', '', ucwords(str_replace('_', ' ', $pluginStem)));
$humanTitle = trim(ucwords(str_replace('-', ' ', $code)));

if ($outputDir === null || $outputDir === '') {
    $target = dirname(__DIR__) . '/server/plugin/' . $code;
} else {
    $target = rtrim($outputDir, '/');
}
if ($target === '') {
    pluginFail('输出目录不能为空');
}
if (file_exists($target) && !is_dir($target)) {
    pluginFail('输出位置已存在且不是目录：' . $target);
}
if (is_dir($target) && !isEmptyDir($target)) {
    pluginFail('输出目录非空，为避免覆盖已停止：' . $target);
}
$targetExisted = is_dir($target);
if (!$targetExisted && !mkdir($target, 0755, true) && !is_dir($target)) {
    pluginFail('无法创建输出目录：' . $target);
}
$repoRoot = dirname(__DIR__);
$resolvedTarget = realpath($target);
$resolvedPluginRoot = realpath($repoRoot . '/server/plugin');
$targetPath = is_string($resolvedTarget) ? str_replace('\\', '/', $resolvedTarget) : '';
$pluginRootPath = is_string($resolvedPluginRoot) ? str_replace('\\', '/', $resolvedPluginRoot) : '';
$inHost = $targetPath !== '' && $pluginRootPath !== '' && str_starts_with($targetPath, $pluginRootPath . '/');
if ($inHost && !is_file($repoRoot . '/server/vendor/autoload.php')) {
    if (!$targetExisted) {
        removeTree($target);
    }
    pluginFail('生成到宿主前需要先安装后端依赖：cd server && composer install');
}

$aiSection = '';
if ($withAi) {
    $aiSection = ",\n  \"ai\": {\n    \"extension\": \"src/AiExtension.php\",\n    \"tools\": true,\n    \"agents\": true,\n    \"knowledge_scopes\": true\n  }";
}
$replaces = [
    '{{PLUGIN_CODE}}' => $code,
    '{{PLUGIN_STEM}}' => $pluginStem,
    '{{PLUGIN_TITLE}}' => $humanTitle,
    '{{NAMESPACE}}' => $namespace,
    '{{NAMESPACE_JSON}}' => str_replace('\\', '\\\\', $namespace),
    '{{NAMESPACE_STEM}}' => $namespaceStem,
    '{{CAMEL_STEM}}' => $camelStem,
    '{{PERMISSION}}' => $permission,
    '{{ERROR_PREFIX}}' => $errorPrefix,
    '{{TABLE_NAME}}' => $tableName,
    '{{AI_SECTION}}' => $aiSection,
];

copyTree(dirname(__FILE__) . '/plugin-templates', $target, $replaces, $withAi);

if ($inHost) {
    $buildLines = [];
    $buildStatus = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repoRoot . '/tools/contract-build') . ' 2>&1', $buildLines, $buildStatus);
    if ($buildStatus !== 0) {
        foreach ($buildLines as $line) {
            fwrite(STDERR, $line . "\n");
        }
        removeTree($target);
        pluginFail('契约产物重建失败，已撤回刚生成的插件，避免宿主启动被卡住');
    }
    echo "PASS 契约产物已随新插件重建\n";
}

echo "PASS 插件骨架已生成：{$target}\n";
echo "下一步：php tools/sand-plugin-check.php {$target}\n";
if ($withAi) {
    echo "已包含 SandAI 扩展声明骨架：src/AiExtension.php\n";
}
