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

// 第三步分步启用：完整验证码 + Cookie 登录链在后续 PR 落地前，先不让
// 新会话/sudo 门禁拦截 FE0 Bearer 前端。类构造默认仍是启用，后续登录 PR
// 把这处装配改回启用并删除本说明。
$sessionGateEnabled = false;

// 进程级数据库连接账本：config/container.php 在 worker 启动后才装载，
// 容器实例不跨进程共享；对象只在首次取库时按活动驱动建立本进程连接。
$definitions = [
    Sandadmin\Infra\Resilience\MemoryCircuitBackend::class => static function (): Sandadmin\Infra\Resilience\MemoryCircuitBackend {
        return new Sandadmin\Infra\Resilience\MemoryCircuitBackend();
    },
    Sandadmin\Infra\Observability\CacheMetrics::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Observability\CacheMetrics {
        $registry = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Observability\CacheMetrics($registry);
    },
    // 组织上下文注入口：宿主固定单组织；产品侧多组织发行版在同一接缝换绑
    // TenantContextProviderInterface 与 ShardResolverInterface，业务与插件不得自造第二套组织上下文。
    Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class => static function (): Sandadmin\Domain\Tenancy\TenantContextProviderInterface {
        return new Sandadmin\Domain\Tenancy\SingleOrgContextProvider();
    },
    Sandadmin\Domain\Tenancy\ShardResolverInterface::class => static function (): Sandadmin\Domain\Tenancy\ShardResolverInterface {
        return new Sandadmin\Domain\Tenancy\DefaultShardResolver();
    },
    Sandadmin\Http\Middleware\OrgContextMiddleware::class => static function (Psr\Container\ContainerInterface $container) use ($sessionGateEnabled): Sandadmin\Http\Middleware\OrgContextMiddleware {
        $provider = $container->get(Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class);
        if (!$provider instanceof Sandadmin\Domain\Tenancy\TenantContextProviderInterface) {
            throw new RuntimeException('组织上下文 provider 未实现 TenantContextProviderInterface');
        }
        $shards = $container->get(Sandadmin\Domain\Tenancy\ShardResolverInterface::class);
        if (!$shards instanceof Sandadmin\Domain\Tenancy\ShardResolverInterface) {
            throw new RuntimeException('组织分片解析器未实现 ShardResolverInterface');
        }

        return new Sandadmin\Http\Middleware\OrgContextMiddleware($provider, $shards, authRequired: $sessionGateEnabled);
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
    Sandadmin\Infra\Db\ProcessDatabase::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Db\ProcessDatabase {
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return $registry->hostDatabase();
    },
    Sandadmin\Infra\Tenancy\OrgConnectionFactory::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Tenancy\OrgConnectionFactory {
        $connections = config('database.connections');
        if (!is_array($connections)) {
            throw new RuntimeException('数据库连接配置缺失');
        }
        $default = config('database.default', 'pgsql');
        if (!is_string($default) || $default === '') {
            $default = 'pgsql';
        }
        $shards = $container->get(Sandadmin\Domain\Tenancy\ShardResolverInterface::class);
        if (!$shards instanceof Sandadmin\Domain\Tenancy\ShardResolverInterface) {
            throw new RuntimeException('组织分片解析器未实现 ShardResolverInterface');
        }

        $database = $container->get(Sandadmin\Infra\Db\ProcessDatabase::class);
        if (!$database instanceof Sandadmin\Infra\Db\ProcessDatabase) {
            throw new RuntimeException('默认数据库连接账本未绑定');
        }
        $registry = $container->get(Sandadmin\Infra\Db\Connection\ConnectionRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Db\Connection\ConnectionRegistry) {
            throw new RuntimeException('命名连接注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Tenancy\OrgConnectionFactory($connections, $default, $shards, null, $database, $registry);
    },
    Sandadmin\Domain\Auth\Authenticator::class => static function (): Sandadmin\Domain\Auth\Authenticator {
        return new Sandadmin\Infra\Auth\LazyAuthenticator(static function (): Sandadmin\Domain\Auth\Authenticator {
            $database = Sandadmin\Infra\Db\ProcessDatabase::fromWebman();
            if (!$database instanceof Sandadmin\Infra\Db\ProcessDatabase) {
                throw new RuntimeException('认证数据库配置不完整');
            }

            $validator = new Sandadmin\Domain\Auth\AuthzVersionValidator(
                new Sandadmin\Infra\Auth\DbalAuthzReader($database->dbal()),
                new Sandadmin\Infra\Auth\DirectAuthzTrigger(),
            );

            return new Sandadmin\Domain\Auth\VersionedAuthenticator(
                new Sandadmin\Infra\Auth\DbalAuthenticator($database->dbal()),
                $validator,
            );
        });
    },
    Sandadmin\Http\Middleware\AuthMiddleware::class => static function (Psr\Container\ContainerInterface $container) use ($sessionGateEnabled): Sandadmin\Http\Middleware\AuthMiddleware {
        $authenticator = $container->get(Sandadmin\Domain\Auth\Authenticator::class);
        if (!$authenticator instanceof Sandadmin\Domain\Auth\Authenticator) {
            throw new RuntimeException('认证器未实现 Authenticator');
        }

        $publicRoutes = $container->get(Sandadmin\Http\AuthPublicRoutes::class);
        if (!$publicRoutes instanceof Sandadmin\Http\AuthPublicRoutes) {
            throw new RuntimeException('公开认证路由登记表未绑定');
        }

        $provider = $container->get(Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class);
        if (!$provider instanceof Sandadmin\Domain\Tenancy\TenantContextProviderInterface) {
            throw new RuntimeException('组织上下文 provider 未实现 TenantContextProviderInterface');
        }

        return new Sandadmin\Http\Middleware\AuthMiddleware(
            $authenticator,
            new Sandadmin\Http\RequestContextStore(),
            $publicRoutes,
            enforcementEnabled: $sessionGateEnabled,
            orgProvider: $provider,
        );
    },
    Sandadmin\Http\Middleware\SudoMiddleware::class => static function () use ($sessionGateEnabled): Sandadmin\Http\Middleware\SudoMiddleware {
        return new Sandadmin\Http\Middleware\SudoMiddleware(enforcementEnabled: $sessionGateEnabled);
    },
];

// 审计运行时只在首次取用时装配；落库连接是本进程业务连接之外的独立物理连接，持久出箱跨进程共享。
$definitions[Sandadmin\Infra\Audit\AuditRuntime::class] = static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Audit\AuditRuntime {
    $auditConfig = Sandadmin\Application\Audit\AuditConfig::fromConfig();
    $auditDatabase = null;
    $connectionFactory = static function () use ($container, &$auditDatabase): Doctrine\DBAL\Connection {
        if (!$auditDatabase instanceof Sandadmin\Infra\Db\ProcessDatabase) {
            $database = $container->get(Sandadmin\Infra\Db\ProcessDatabase::class);
            if (!$database instanceof Sandadmin\Infra\Db\ProcessDatabase) {
                throw new RuntimeException('ProcessDatabase 容器实例类型非法');
            }
            $auditDatabase = $database->independent();
        }
        // 每个审计批次是一个独立执行单元；只在批次边界重验/重建，绝不中途切换物理连接。
        $auditDatabase->beginUse();

        return $auditDatabase->dbal();
    };

    return Sandadmin\Infra\Audit\AuditRuntimeFactory::createLazy(
        $connectionFactory,
        $auditConfig->batchSize,
        $auditConfig->maxBuffered,
        $auditConfig->maxBufferedBytes,
        $auditConfig->flushSeconds,
        $auditConfig->shutdownSweepSeconds,
        $auditConfig->shutdownReportSeconds,
    );
};

// 业务模块只依赖窄 recorder 端口；持久出箱由专用 audit_relay 进程统一投递。
$definitions[Sandadmin\Domain\Audit\AuditRecorder::class] = static function (Psr\Container\ContainerInterface $container): Sandadmin\Domain\Audit\AuditRecorder {
    $runtime = $container->get(Sandadmin\Infra\Audit\AuditRuntime::class);
    if (!$runtime instanceof Sandadmin\Infra\Audit\AuditRuntime) {
        throw new RuntimeException('AuditRuntime 容器实例类型非法');
    }

    return $runtime->recorder;
};

$container->addDefinitions($definitions);

return $container;
