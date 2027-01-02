<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 在独立进程里执行一次包操作；第五个参数为 kill 时，替换完插件路由清单后 SIGKILL 自己，
// 留下真实的发布中断现场。否则把执行结果按 JSON 输出。
// 用法：php package-publish-child.php <install|upgrade|uninstall|recover> <临时仓> <工作目录> <安装包> [kill]

use Sandadmin\Module\Package\FileAssemblyPort;
use Sandadmin\Module\Package\MemoryPluginRegistry;
use Sandadmin\Module\Package\PackageExecutor;
use Sandadmin\Module\Package\PluginDatabaseFacts;

[, $operation, $repo, $work, $zip] = $argv;
$kill = ($argv[5] ?? '') === 'kill';
require dirname(__DIR__, 4) . '/vendor/autoload.php';

$port = FileAssemblyPort::forWorkDir($work, $repo, static function (string $rel) use ($kill): void {
    if ($kill && str_ends_with($rel, 'plugin-routes.generated.json')) {
        fwrite(STDOUT, 'publishing');
        posix_kill((int) getmypid(), SIGKILL);
    }
});
$executor = new PackageExecutor(
    registry: new MemoryPluginRegistry($work . '/registry.state'),
    repoRoot: $repo,
    pluginDir: $repo . '/server/plugin',
    workDir: $work,
    databaseFacts: PluginDatabaseFacts::of('pgsql', '15.8'),
    buildManifest: $repo . '/server/build-manifest.json',
    assemblyPort: $port,
);
$result = match ($operation) {
    'install' => $executor->install($zip, null, allowUnsigned: true),
    'upgrade' => $executor->upgrade($zip, null, allowUnsigned: true),
    'uninstall' => $executor->uninstall('sand-hello'),
    default => $executor->recover(),
};
echo $result['result'] . ($result['problems'] === [] ? '' : ' ' . implode('; ', $result['problems']));
