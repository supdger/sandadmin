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
    // 组织上下文注入口：宿主固定单组织；产品侧多组织发行版在同一接缝换绑
    // TenantContextProviderInterface 与 ShardResolverInterface，业务与插件不得自造第二套组织上下文。
    Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class => static function (): Sandadmin\Domain\Tenancy\TenantContextProviderInterface {
        return new Sandadmin\Domain\Tenancy\SingleOrgContextProvider();
    },
    Sandadmin\Domain\Tenancy\ShardResolverInterface::class => static function (): Sandadmin\Domain\Tenancy\ShardResolverInterface {
        return new Sandadmin\Domain\Tenancy\DefaultShardResolver();
    },
    Sandadmin\Http\Middleware\OrgContextMiddleware::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Http\Middleware\OrgContextMiddleware {
        $provider = $container->get(Sandadmin\Domain\Tenancy\TenantContextProviderInterface::class);
        if (!$provider instanceof Sandadmin\Domain\Tenancy\TenantContextProviderInterface) {
            throw new RuntimeException('组织上下文 provider 未实现 TenantContextProviderInterface');
        }
        $shards = $container->get(Sandadmin\Domain\Tenancy\ShardResolverInterface::class);
        if (!$shards instanceof Sandadmin\Domain\Tenancy\ShardResolverInterface) {
            throw new RuntimeException('组织分片解析器未实现 ShardResolverInterface');
        }
        $publicRoutes = $container->get(Sandadmin\Http\AuthPublicRoutes::class);
        if (!$publicRoutes instanceof Sandadmin\Http\AuthPublicRoutes) {
            throw new RuntimeException('公开认证路由登记表未绑定');
        }

        return new Sandadmin\Http\Middleware\OrgContextMiddleware($provider, $shards, null, null, $publicRoutes);
    },
    Sandadmin\Infra\Observability\CacheMetrics::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Observability\CacheMetrics {
        $registry = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$registry instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Observability\CacheMetrics($registry);
    },
    Sandadmin\Infra\Db\ProcessDatabase::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Infra\Db\ProcessDatabase {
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
        $metrics = $container->get(Sandadmin\Infra\Observability\MetricsRegistry::class);
        if (!$metrics instanceof Sandadmin\Infra\Observability\MetricsRegistry) {
            throw new RuntimeException('指标注册表容器实例类型非法');
        }

        return new Sandadmin\Infra\Tenancy\OrgConnectionFactory($connections, $default, $shards, null, $database, $metrics);
    },
    Sandadmin\Domain\Auth\Authenticator::class => static function (): Sandadmin\Domain\Auth\Authenticator {
        return new Sandadmin\Infra\Auth\LazyAuthenticator(static function (): Sandadmin\Domain\Auth\Authenticator {
            $database = Sandadmin\Infra\Db\ProcessDatabase::fromWebman();
            if (!$database instanceof Sandadmin\Infra\Db\ProcessDatabase) {
                throw new RuntimeException('认证数据库配置不完整');
            }

            return new Sandadmin\Infra\Auth\DbalAuthenticator($database->dbal());
        });
    },
    Sandadmin\Http\Middleware\AuthMiddleware::class => static function (Psr\Container\ContainerInterface $container): Sandadmin\Http\Middleware\AuthMiddleware {
        $authenticator = $container->get(Sandadmin\Domain\Auth\Authenticator::class);
        if (!$authenticator instanceof Sandadmin\Domain\Auth\Authenticator) {
            throw new RuntimeException('认证器未实现 Authenticator');
        }

        $publicRoutes = $container->get(Sandadmin\Http\AuthPublicRoutes::class);
        if (!$publicRoutes instanceof Sandadmin\Http\AuthPublicRoutes) {
            throw new RuntimeException('公开认证路由登记表未绑定');
        }

        return new Sandadmin\Http\Middleware\AuthMiddleware($authenticator, new Sandadmin\Http\RequestContextStore(), $publicRoutes);
    },
]);

return $container;
