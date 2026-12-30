<?php

declare(strict_types=1);

/**
 * This file is part of webman.
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the MIT-LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @author    walkor<walkor@workerman.net>
 * @copyright walkor<walkor@workerman.net>
 * @link      http://www.workerman.net/
 * @license   http://www.opensource.org/licenses/mit-license.php MIT License
 */

use support\Log;
use support\Request;
use Sandadmin\Bootstrap\KernelLocationGuard;
use Sandadmin\Module\Setup\SetupLayout;
use Sandadmin\Process\Http;

global $argv;

if (!class_exists(KernelLocationGuard::class)) {
    throw new RuntimeException('SandAdmin 内核缺失：未检测到可用内核源码或正式发包内核，拒绝启动。');
}
// 主进程加载配置阶段提前执行双模与双份内核预检（fail-closed）
$kernelPaths = KernelLocationGuard::assert(base_path());

$monitorDirs = [
    app_path(),
    config_path(),
    $kernelPaths->hostRoot('process'),
    $kernelPaths->hostRoot('support'),
    SetupLayout::fromServerRoot($kernelPaths->hostRoot())->envFile,
];
if ($kernelPaths->isLocal()) {
    $monitorDirs[] = $kernelPaths->kernelResourceDir();
    $monitorDirs[] = $kernelPaths->kernelSrcDir();
}
foreach (['/*/app', '/*/config', '/*/api'] as $pluginGlob) {
    $matched = glob($kernelPaths->pluginDir() . $pluginGlob);
    if (is_array($matched)) {
        foreach ($matched as $dir) {
            $monitorDirs[] = $dir;
        }
    }
}

return [
    'webman' => [
        'handler' => Http::class,
        // 空串按未配置回落默认拼装（listen 串没有 '0' 这类合法 falsy 值）
        'listen' => env('SANDADMIN_SERVER_LISTEN') ?: 'http://127.0.0.1:' . (env('SANDADMIN_SERVER_PORT') ?: 8791),
        // 压测/开发可经 SANDADMIN_WEB_WORKERS 固定为 1，验证「每进程挂路数」口径
        'count' => max(1, (int) env('SANDADMIN_WEB_WORKERS', \Sandadmin\Infra\Db\ConnectionBudget::defaultWebWorkers(cpu_count()))),
        'user' => '',
        'group' => '',
        'reusePort' => false,
        'eventLoop' => '',
        'context' => [],
        'constructor' => [
            'requestClass' => Request::class,
            'logger' => Log::channel('default'),
            'appPath' => app_path(),
            'publicPath' => public_path()
        ]
    ],
    // File update detection and automatic reload
    'monitor' => [
        'handler' => app\process\Monitor::class,
        'reloadable' => false,
        'constructor' => [
            // Monitor these directories
            'monitorDir' => $monitorDirs,
            // Files with these suffixes will be monitored
            'monitorExtensions' => [
                'php', 'html', 'htm', 'env'
            ],
            'options' => [
                'enable_file_monitor' => !in_array('-d', $argv) && DIRECTORY_SEPARATOR === '/',
                'enable_memory_monitor' => DIRECTORY_SEPARATOR === '/',
            ]
        ]
    ],
];
