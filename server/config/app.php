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

use Sandadmin\Infra\AssemblyConfig;
use support\Request;

// 各启动入口都最先执行 app.php，因此在这里拦住未经装配校验的启动。
AssemblyConfig::assertMounted(base_path());

return [
    // 默认关闭；仅开发机在 .env 设 APP_DEBUG=true。APP_ENV=production 时开启会拒绝启动（Sandadmin\Bootstrap\ProductionDebugGuard）。
    'debug' => filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN),
    'error_reporting' => E_ALL,
    'default_timezone' => 'Asia/Shanghai',
    'request_class' => Request::class,
    'public_path' => base_path() . DIRECTORY_SEPARATOR . 'public',
    'runtime_path' => \Sandadmin\Module\Setup\SetupLayout::fromServerRoot(base_path(false))->runtimeRoot,
    'controller_suffix' => 'Controller',
    'controller_reuse' => false,
    // 插件安装产物根目录（composer 发布到 server/plugin/，非源码权威）
    'plugin_dir' => env('SAND_PLUGIN_DIR', base_path() . DIRECTORY_SEPARATOR . 'plugin'),
];
