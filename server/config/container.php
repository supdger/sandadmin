<?php

declare(strict_types=1);

/**
 * Here is the container.
 *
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
    Sandadmin\Infra\Observability\WorkerMonitor::class => static fn (): Sandadmin\Infra\Observability\WorkerMonitor => new Sandadmin\Infra\Observability\WorkerMonitor(),
    Sandadmin\Infra\Observability\CacheMetrics::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Observability\CacheMetrics {
        $registry = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Observability\CacheMetrics($registry);
    },
    Sandadmin\Infra\Db\Connection\ConnectionRegistry::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Db\Connection\ConnectionRegistry {
        $databaseConfig = config('database');
        if (!is_array($databaseConfig)) {
            throw new RuntimeException('数据库配置缺失');
        }
        $metrics = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$metrics instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return Sandadmin\Infra\Db\Connection\ConnectionRegistry::fromDatabaseConfig(
            $databaseConfig,
            Sandadmin\Infra\Db\Observation\SqlLogObserver::fromWebman(),
            $metrics,
        );
    },
    Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionLifecycleInterface) {
            throw new RuntimeException('连接生命周期容器实例类型非法');
        }

        return $registry;
    },
    // SandAI 插件扩展清单：每进程读一次插件配置，之后只读复用。
    Sandadmin\Module\Ai\AiExtensionCatalog::class => static fn (): Sandadmin\Module\Ai\AiExtensionCatalog => Sandadmin\Module\Ai\AiExtensionCatalog::fromConfig(),
    Sandadmin\Infra\Db\ProcessDatabase::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Db\ProcessDatabase {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return $registry->hostDatabase();
    },
]);

return $container;
