<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\ShardResolverInterface;
use Sandadmin\Domain\Tenancy\DefaultShardResolver;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Observability\MetricsRegistry;
use support\Container;

/**
 * 组织连接工厂：当前请求组织 → 分片键 → 连接名 → 进程级连接账本。
 * 连接账本是真·进程级资源；组织上下文不放进本对象，每次取用都重新
 * 从活动请求作用域解析，禁止默认连接旁路或跨请求沿用旧组织。
 */
final class OrgConnectionFactory
{
    /** @var array<string, ProcessDatabase> */
    private array $databases = [];

    /**
     * @param array<string, mixed> $connections
     */
    public function __construct(
        private readonly array $connections,
        private readonly string $defaultConnection = 'pgsql',
        private readonly ShardResolverInterface $shards = new DefaultShardResolver(),
        private readonly ?OrgContextStore $orgContexts = null,
        private readonly ?ProcessDatabase $defaultDatabase = null,
        private readonly ?MetricsRegistry $metrics = null,
    ) {
    }

    public static function fromWebman(?ShardResolverInterface $shards = null, ?OrgContextStore $orgContexts = null): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        if (class_exists(Container::class) && $shards === null && $orgContexts === null) {
            try {
                $container = Container::instance();
                $candidate = $container instanceof \Psr\Container\ContainerInterface ? $container->get(self::class) : null;
                if ($candidate instanceof self) {
                    return $candidate;
                }
            } catch (\Throwable) {
                // CLI/测试没有容器定义：按一次性进程对象处理。
            }
        }
        $connections = config('database.connections');
        if (!is_array($connections)) {
            return null;
        }
        $default = config('database.default', 'pgsql');
        if (!is_string($default) || $default === '') {
            $default = 'pgsql';
        }

        $namedConnections = [];
        foreach ($connections as $name => $connectionConfig) {
            if (is_string($name)) {
                $namedConnections[$name] = $connectionConfig;
            }
        }

        $defaultDatabase = null;
        $metrics = null;
        if (class_exists(Container::class)) {
            try {
                $container = Container::instance();
                $candidate = $container instanceof \Psr\Container\ContainerInterface ? $container->get(ProcessDatabase::class) : null;
                if ($candidate instanceof ProcessDatabase) {
                    $defaultDatabase = $candidate;
                }
                $metricCandidate = $container instanceof \Psr\Container\ContainerInterface ? $container->get(MetricsRegistry::class) : null;
                if ($metricCandidate instanceof MetricsRegistry) {
                    $metrics = $metricCandidate;
                }
            } catch (\Throwable) {
                // CLI/测试没有容器定义：按连接名自建。
            }
        }

        return new self($namedConnections, $default, $shards ?? new DefaultShardResolver(), $orgContexts, $defaultDatabase, $metrics);
    }

    public function requireDbal(): Connection
    {
        return $this->requireDatabase()->dbal();
    }

    public function requireDatabase(): ProcessDatabase
    {
        $context = ($this->orgContexts ?? new OrgContextStore())->requireCurrent();
        $org = $context->org();

        return $this->processDatabaseForOrg($org);
    }

    private function processDatabaseForOrg(OrgContextInterface $org): ProcessDatabase
    {
        $shardKey = $org->shardKey();
        $connectionName = $this->shards->connectionNameOf($shardKey);
        if ($connectionName === '') {
            throw new \RuntimeException('组织分片连接名不能为空');
        }
        if ($connectionName === ShardResolverInterface::DEFAULT_CONNECTION && $this->defaultDatabase instanceof ProcessDatabase) {
            return $this->defaultDatabase;
        }
        $existing = $this->databases[$connectionName] ?? null;
        if ($existing instanceof ProcessDatabase) {
            return $existing;
        }
        $config = $this->configFor($connectionName);
        $database = new ProcessDatabase($config, $this->metrics);
        $this->databases[$connectionName] = $database;

        return $database;
    }

    /** @return array<array-key, mixed> */
    private function configFor(string $connectionName): array
    {
        $key = $connectionName;
        if ($connectionName === ShardResolverInterface::DEFAULT_CONNECTION) {
            $key = $this->defaultConnection;
        }
        $config = $this->connections[$key] ?? null;
        if (!is_array($config) && $connectionName === ShardResolverInterface::DEFAULT_CONNECTION) {
            $config = $this->connections['pgsql'] ?? null;
        }
        if (!is_array($config)) {
            throw new \RuntimeException('组织分片数据库连接配置缺失');
        }

        return $config;
    }
}
