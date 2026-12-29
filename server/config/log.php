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

return [
    'default' => [
        // 留存策略（T-4/N9/X5）：security 类下限 6 个自然月（折 184 天）不可调低，
        // general 类缺省 183 天、可下调到 30 天；低于下限由 LogRetentionGuard
        // 拒绝启动。库表日志（审计、登录日志表）清理同样从 LogRetentionPolicy 取天数。
        'retention' => ['kind' => 'general', 'days' => 183],
        // RequestScope processor：请求/任务执行期把 request_id（任务另带
        // task_id、attempt）注入 record.extra，无绑定时不产生字段、不报错。
        'processors' => [
            ['class' => Sandadmin\Infra\Log\RequestScope::class, 'constructor' => []],
        ],
        'handlers' => [
            [
                'class' => Sandadmin\Infra\Log\SizeRotatingFileHandler::class,
                'constructor' => [
                    runtime_path() . '/logs/webman.log',
                    // 低输出时约等于留存天数 + 1 个按天文件；高输出时该份数同时是容量安全阀。
                    184, //$maxFiles
                    Monolog\Logger::DEBUG,
                    2 * 1024 * 1024, //$maxBytes：单文件 2 MiB，普通通道总占用约 368 MiB 封顶
                ],
                // 单行 JSON（time/level/channel/message/context/request_id…），
                // 供日志平台直接检索；契约见 docs/observability/。
                'formatter' => [
                    'class' => Sandadmin\Infra\Log\JsonLogFormatter::class,
                    'constructor' => [],
                ],
            ]
        ],
    ],
    // 安全类日志通道：登录、操作、审计、找回/双因素、权限变更等安全事件写这里。
    // 下限 6 个自然月不可调低，按最长跨度折 184 天（X5）；maxFiles = 天数 + 1。
    'security' => [
        'retention' => ['kind' => 'security', 'days' => 184],
        'processors' => [
            ['class' => Sandadmin\Infra\Log\RequestScope::class, 'constructor' => []],
        ],
        'handlers' => [
            [
                'class' => Sandadmin\Infra\Log\SizeRotatingFileHandler::class,
                'constructor' => [
                    runtime_path() . '/logs/security.log',
                    185, //$maxFiles
                    Monolog\Logger::INFO,
                    2 * 1024 * 1024, //$maxBytes：单文件 2 MiB，安全通道总占用约 370 MiB 封顶
                ],
                'formatter' => [
                    'class' => Sandadmin\Infra\Log\JsonLogFormatter::class,
                    'constructor' => [],
                ],
            ]
        ],
    ],
];
