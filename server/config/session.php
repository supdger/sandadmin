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

use Webman\Session\FileSessionHandler;
use Webman\Session\RedisSessionHandler;
use Webman\Session\RedisClusterSessionHandler;

$sessionDriver = env('SESSION_DRIVER', 'file');
// 生产多实例必须显式选 redis：文件会话不跨实例，身份无法确认时按既有失败契约 503
$sessionHandler = in_array($sessionDriver, ['redis', 'redis_cluster'], true)
    ? ($sessionDriver === 'redis_cluster' ? RedisClusterSessionHandler::class : RedisSessionHandler::class)
    : FileSessionHandler::class;

return [

    'type' => $sessionDriver, // file or redis or redis_cluster（SESSION_DRIVER）

    'handler' => $sessionHandler,

    'config' => [
        'file' => [
            'save_path' => runtime_path() . '/sessions',
        ],
        'redis' => [
            // 会话专用物理实例（noeviction），与可淘汰缓存实例分离
            'host' => env('REDIS_SESSION_HOST') ?: env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_SESSION_PORT', 6379),
            'auth' => env('REDIS_SESSION_PASSWORD', env('REDIS_PASSWORD', '')),
            'timeout' => 2,
            'database' => (int) env('REDIS_SESSION_DB', 0),
            'prefix' => 'redis_session_',
        ],
        'redis_cluster' => [
            'host' => ['127.0.0.1:7000', '127.0.0.1:7001', '127.0.0.1:7001'],
            'timeout' => 2,
            'auth' => '',
            'prefix' => 'redis_session_',
        ]
    ],

    'session_name' => 'PHPSID',

    'auto_update_timestamp' => false,

    'lifetime' => 7*24*60*60,

    'cookie_lifetime' => 365*24*60*60,

    'cookie_path' => '/',

    'domain' => '',

    'http_only' => true,

    'secure' => false,

    'same_site' => '',

    'gc_probability' => [1, 1000],

];
