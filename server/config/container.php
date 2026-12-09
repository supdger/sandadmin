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

$container = new Webman\Container;

// 进程级数据库连接账本：config/container.php 在 worker 启动后才装载，
// 容器实例不跨进程共享；对象只在首次取库时按活动驱动建立本进程连接。
$container->addDefinitions([
    Sandadmin\Infra\Observability\CacheMetrics::class => static function (Webman\Container $container): Sandadmin\Infra\Observability\CacheMetrics {
        $registry = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Observability\CacheMetrics($registry);
    },
    Sandadmin\Infra\Db\ProcessDatabase::class => static function (Webman\Container $container): Sandadmin\Infra\Db\ProcessDatabase {
        $database = null;
        $default = config('database.default');
        if (is_string($default) && $default !== '') {
            $candidate = config('database.connections.' . $default);
            $database = is_array($candidate) ? $candidate : null;
        }
        if (!is_array($database)) {
            $database = config('database.connections.pgsql');
        }
        if (!is_array($database)) {
            throw new RuntimeException('数据库配置缺失');
        }

        $metrics = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$metrics instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Db\ProcessDatabase($database, $metrics);
    },
]);

return $container;
