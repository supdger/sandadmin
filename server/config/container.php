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

// 进程级数据库连接账本与插件受控服务：config/container.php 在 worker 启动后才装载，
// 容器实例不跨进程共享；对象只在首次取库时按活动驱动建立本进程连接。
$container->addDefinitions([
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
    // 插件受控运行态与宿主数据查询服务（controlled_service）：只向插件暴露最小化契约，不暴露原始宿主连接。
    Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Db\Connection\DeferredPluginRegistry($registry);
    },
    Sandadmin\Domain\Plugin\HostPermissionProbeInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\HostPermissionProbeInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Application\Plugin\HostPermissionProbeService($registry->host());
    },
    Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Application\Plugin\HostOrgQueryService($registry->host());
    },
    Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Application\Plugin\HostTaskQueryService($registry->host());
    },
    Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Application\Plugin\HostAuditQueryService($registry->host());
    },
    Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Application\Plugin\HostHealthQueryService($registry->host());
    },
    Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface::class => static fn (): Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface => new Sandadmin\Application\Plugin\SnowflakeIdService(),
    Sandadmin\Application\Plugin\PluginSdk::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Application\Plugin\PluginSdk {
        $runtimeStatus = $container->get(Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface::class);
        $permissionProbe = $container->get(Sandadmin\Domain\Plugin\HostPermissionProbeInterface::class);
        $orgStats = $container->get(Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface::class);
        $taskSummary = $container->get(Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface::class);
        $auditSummary = $container->get(Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface::class);
        $healthSummary = $container->get(Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface::class);
        $idGenerator = $container->get(Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface::class);
        if (
            !$runtimeStatus instanceof Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface
            || !$permissionProbe instanceof Sandadmin\Domain\Plugin\HostPermissionProbeInterface
            || !$orgStats instanceof Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface
            || !$taskSummary instanceof Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface
            || !$auditSummary instanceof Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface
            || !$healthSummary instanceof Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface
            || !$idGenerator instanceof Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface
        ) {
            throw new RuntimeException('插件 SDK 容器绑定类型非法');
        }

        return new Sandadmin\Application\Plugin\PluginSdk(
            $runtimeStatus,
            $permissionProbe,
            $orgStats,
            $taskSummary,
            $auditSummary,
            $healthSummary,
            $idGenerator,
        );
    },
]);

return $container;
