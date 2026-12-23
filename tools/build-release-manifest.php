#!/usr/bin/env php
<?php

declare(strict_types=1);

// 生成生产发行候选的权威文件清单：每个普通文件登记 sha256，
// 软链接登记目标，并显式携带开发期 CRUD MCP 零残留校验声明。
//   php tools/build-release-manifest.php --src=DIR --out=FILE [--package=NAME]

$src = null;
$out = null;
$package = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--src=')) {
        $src = substr($arg, strlen('--src='));
    } elseif (str_starts_with($arg, '--out=')) {
        $out = substr($arg, strlen('--out='));
    } elseif (str_starts_with($arg, '--package=')) {
        $package = substr($arg, strlen('--package='));
    } else {
        fwrite(STDERR, "用法：php {$argv[0]} --src=DIR --out=FILE [--package=NAME]\n");
        exit(2);
    }
}
if ($src === null || $out === null) {
    fwrite(STDERR, "缺少 --src 或 --out\n");
    exit(2);
}
$root = realpath($src);
if ($root === false || !is_dir($root)) {
    fwrite(STDERR, "src 不存在：{$src}\n");
    exit(2);
}

/** @return list<string> */
function releaseManifestListEntries(string $root): array
{
    $entries = [];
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
        $entries[] = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
    }
    sort($entries, SORT_STRING);
    return $entries;
}

function releaseManifestInvalidPath(string $path): bool
{
    return $path === ''
        || str_starts_with($path, '/')
        || str_contains($path, "\0")
        || preg_match('#(?:^|/)\.\.(?:/|$)#', $path) === 1;
}

$files = [];
$links = [];
foreach (releaseManifestListEntries($root) as $rel) {
    if (releaseManifestInvalidPath($rel)) {
        fwrite(STDERR, "制品含非法相对路径：{$rel}\n");
        exit(1);
    }
    $full = $root . '/' . $rel;
    if (is_link($full)) {
        $target = readlink($full);
        if (!is_string($target) || $target === '') {
            fwrite(STDERR, "软链接目标读取失败：{$rel}\n");
            exit(1);
        }
        $links[$rel] = $target;
        continue;
    }
    $hash = hash_file('sha256', $full);
    if (!is_string($hash)) {
        fwrite(STDERR, "文件 sha256 读取失败：{$rel}\n");
        exit(1);
    }
    $files[$rel] = ['sha256' => $hash];
}

$devCrudMcpForbiddenPaths = [
    'server/plugin/sandadmin/src/Infra/Mcp/Dev/**',
    'server/plugin/sandadmin/src/Infra/Mcp/DevTokenVerifier.php',
    'server/plugin/sandadmin/src/Infra/Mcp/McpGate.php',
    'server/plugin/sandadmin/src/Infra/Mcp/WindowRateLimiter.php',
    'server/plugin/sandadmin/src/Infra/Mcp/LogAuditSink.php',
    'server/plugin/sandadmin/src/Http/McpController.php',
    'server/plugin/sandadmin/config/mcp.php',
];
$devCrudMcpForbiddenSymbols = [
    'SAND_MCP_DEV_TOKEN',
    'mcp:dev',
    '/api/admin/mcp',
    'dev_crud',
    'crud_mcp',
    'crud-mcp',
    'CrudMcp',
];

$manifest = [
    'format_version' => 1,
    'manifest_kind' => 'authoritative-release-file-manifest',
    'package' => $package,
    'files' => $files,
    'symlinks' => $links,
    'required' => [
        'server/start.php',
        'server/webman',
        'server/vendor/autoload.php',
    ],
    'forbidden' => $devCrudMcpForbiddenPaths,
    'dev_crud_mcp_zero' => [
        'forbidden_paths' => $devCrudMcpForbiddenPaths,
        'forbidden_symbols' => $devCrudMcpForbiddenSymbols,
    ],
];

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (!is_string($json)) {
    fwrite(STDERR, "发行清单 JSON 编码失败\n");
    exit(1);
}
$dir = dirname($out);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "发行清单目录创建失败：{$dir}\n");
    exit(1);
}
if (file_put_contents($out, $json . "\n") === false) {
    fwrite(STDERR, "发行清单写入失败：{$out}\n");
    exit(1);
}

echo 'PASS 权威发行清单已生成：' . count($files) . ' 个文件，' . count($links) . " 个软链接\n";
exit(0);
