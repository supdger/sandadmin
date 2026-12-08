<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Health\DatabaseMetrics;
use Sandadmin\Infra\Plugin\PluginConnectionIdentity;
use Sandadmin\Infra\Plugin\PluginDatabase;
use support\Container;

/** 逻辑连接注册表：保存不可变规格、懒建物理连接槽并校验目标和预算。 */
final class ConnectionRegistry
{
    /** @var array<string, ConnectionDefinition> */
    private readonly array $definitions;

    /** @var array<string, Closure(): Connection> */
    private readonly array $primaryFactories;

    /** @var array<string, Closure(): Connection> */
    private readonly array $replicaFactories;

    /** @var array<string, RoutedDatabase> */
    private array $routed = [];

    /** @var array<string, ReplicaHeartbeat> */
    private array $heartbeats = [];

    /**
     * @param array<string, ConnectionDefinition> $definitions
     * @param array<string, callable(): Connection> $primaryFactories
     * @param array<string, callable(): Connection> $replicaFactories
     */
    public function __construct(
        array $definitions,
        array $primaryFactories,
        array $replicaFactories = [],
        private readonly DatabaseMetrics $metrics = new DatabaseMetrics(),
        private readonly string $deploymentDomain = 'local',
    ) {
        if ($deploymentDomain === '' || strlen($deploymentDomain) > 128) {
            throw new \InvalidArgumentException('部署域非法');
        }
        if (!isset($definitions['host'])) {
            throw new \InvalidArgumentException('连接注册表缺少 host 逻辑连接');
        }
        $targets = [];
        foreach ($definitions as $name => $definition) {
            if ($name !== $definition->logicalName) {
                throw new \InvalidArgumentException('连接注册表逻辑名索引不一致');
            }
            if (!isset($primaryFactories[$name])) {
                throw new \InvalidArgumentException('连接注册表缺少写主连接工厂');
            }
            if ($definition->actualSlots() > $definition->slotLimit) {
                throw new \InvalidArgumentException('连接实际槽位超过声明预算');
            }
            foreach (array_filter([$definition->primaryTargetKey(), $definition->replicaTargetKey()]) as $target) {
                if (isset($targets[$target])) {
                    throw new \InvalidArgumentException('发现重复有效物理目标：' . $targets[$target] . ' 与 ' . $name);
                }
                $targets[$target] = $name;
            }
            if ($definition->hasReplica() && !isset($replicaFactories[$name])) {
                throw new \InvalidArgumentException('连接注册表缺少副本连接工厂');
            }
        }
        $this->definitions = $definitions;
        $this->primaryFactories = array_map(Closure::fromCallable(...), $primaryFactories);
        $this->replicaFactories = array_map(Closure::fromCallable(...), $replicaFactories);
    }

    /** @param array<array-key, mixed> $databaseConfig */
    public static function fromConfig(array $databaseConfig, ?DatabaseMetrics $metrics = null): self
    {
        $topology = $databaseConfig['topology'] ?? null;
        if (!is_array($topology)) {
            throw new \InvalidArgumentException('数据库拓扑配置缺失');
        }
        $primary = $topology['primary'] ?? null;
        if (!is_array($primary)) {
            throw new \InvalidArgumentException('数据库写主拓扑缺失');
        }
        $replicas = $topology['replicas'] ?? [];
        if (!is_array($replicas)) {
            throw new \InvalidArgumentException('数据库副本拓扑必须是列表');
        }
        if (count($replicas) > 1) {
            throw new \InvalidArgumentException('首版最多配置一个只读副本');
        }
        $routing = is_array($databaseConfig['routing'] ?? null) ? $databaseConfig['routing'] : [];
        $maxLag = self::intRange($routing['max_lag_seconds'] ?? 10, 5, 30, '副本延迟阈值');
        $sticky = self::intRange($routing['sticky_seconds'] ?? 15, 5, 120, '写后读粘滞窗口');
        $epoch = $topology['epoch'] ?? null;
        $primaryNormalized = DatabaseConfig::normalize($primary);
        $replicaNormalized = null;
        if ($replicas !== []) {
            $replica = $replicas[0] ?? null;
            if (!is_array($replica)) {
                throw new \InvalidArgumentException('数据库副本拓扑项非法');
            }
            $replicaNormalized = DatabaseConfig::normalize($replica);
        }
        $host = new ConnectionDefinition(
            'host',
            'host',
            $primaryNormalized['driver'],
            'host',
            $primaryNormalized,
            $replicaNormalized,
            'host',
            4,
            is_string($epoch) ? $epoch : null,
            $maxLag,
            $sticky,
            'sand_system_',
        );
        $definitions = ['host' => $host];
        $primaryFactories = ['host' => static function () use ($primary): Connection {
            return DbalConnection::connection($primary);
        }];
        $replicaFactories = [];
        $replicaConfig = $replicas[0] ?? null;
        if ($replicaNormalized !== null && is_array($replicaConfig)) {
            $replicaDatabase = new ProcessDatabase($replicaConfig);
            $replicaFactories['host'] = static fn (): Connection => $replicaDatabase->dbal();
        }

        $plugins = $databaseConfig['plugins'] ?? [];
        if (!is_array($plugins)) {
            throw new \InvalidArgumentException('数据库插件连接配置非法');
        }
        foreach ($plugins as $name => $spec) {
            if (!is_string($name) || !is_array($spec)) {
                continue;
            }
            $parsed = self::pluginDefinition($name, $spec, $maxLag, $sticky);
            $definitions[$name] = $parsed;
            $primaryConfig = $spec['primary'] ?? null;
            if (!is_array($primaryConfig)) {
                throw new \InvalidArgumentException('插件连接缺少写主配置');
            }
            $primaryDatabase = new ProcessDatabase($primaryConfig);
            $primaryFactories[$name] = static fn (): Connection => $primaryDatabase->dbal();
            $replicaConfig = $spec['replica'] ?? null;
            if (is_array($replicaConfig)) {
                $replicaDatabase = new ProcessDatabase($replicaConfig);
                $replicaFactories[$name] = static fn (): Connection => $replicaDatabase->dbal();
            }
        }

        $domain = $databaseConfig['deployment_domain'] ?? null;
        if (!is_string($domain) || $domain === '') {
            throw new \InvalidArgumentException('部署域配置缺失');
        }

        return new self($definitions, $primaryFactories, $replicaFactories, $metrics ?? DatabaseMetrics::shared(), $domain);
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        $database = config('database');
        if (!is_array($database)) {
            return null;
        }
        try {
            if (class_exists(Container::class)) {
                $container = Container::instance();
                $candidate = $container instanceof \Psr\Container\ContainerInterface ? $container->get(self::class) : null;
                if ($candidate instanceof self) {
                    return $candidate;
                }
            }

            return self::fromConfig($database);
        } catch (\Throwable) {
            return null;
        }
    }

    public function host(): RoutedDatabase
    {
        return $this->routed['host'] ??= $this->createRouted($this->definitions['host']);
    }

    /** 插件身份只能由注册表按已审核拓扑签发，调用方不能自带 owner/prefix 伪造。 */
    public function pluginDatabase(string $plugin, string $name): PluginDatabase
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            throw new \InvalidArgumentException('插件命名连接未登记');
        }
        if ($plugin !== $definition->owner) {
            throw new \InvalidArgumentException('插件命名连接所有者不符');
        }
        $owner = new PluginConnectionIdentity($plugin, $name, $definition->tablePrefix, $definition->slotLimit);
        if (!$owner->runtimeSupported()) {
            throw new \InvalidArgumentException('运行期只接通 outbox=none 且 audit_sink=none 的命名连接');
        }

        return new PluginDatabase($owner, $this->routed[$name] ??= $this->createRouted($definition));
    }


    /** 心跳进程内部使用；不作为业务连接入口。 */
    public function maintenanceRouting(string $name): ?RoutedDatabase
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition) {
            return null;
        }

        return $this->routed[$name] ??= $this->createRouted($definition);
    }

    /** 用该逻辑连接自己的主/从账本采样，不复用宿主连接单例。 */
    public function sampleReplica(string $name): ?ReplicaSample
    {
        $definition = $this->definitions[$name] ?? null;
        if (!$definition instanceof ConnectionDefinition || !$definition->hasReplica()) {
            return null;
        }

        return ($this->routed[$name] ??= $this->createRouted($definition))->sampleReplica();
    }

    public function deploymentDomain(): string
    {
        return $this->deploymentDomain;
    }

    public function beginUse(): DatabaseUse
    {
        return DatabaseUse::begin($this->definitions['host']->epoch);
    }

    /** @return array<string, ConnectionDefinition> */
    public function definitions(): array
    {
        return $this->definitions;
    }

    private function createRouted(ConnectionDefinition $definition): RoutedDatabase
    {
        $name = $definition->logicalName;
        $heartbeat = $this->heartbeats[$name] ??= new ReplicaHeartbeat($name);
        $primaryFactory = $this->primaryFactories[$name];
        $replicaFactory = $this->replicaFactories[$name] ?? null;
        $stickiness = null;
        if ($definition->hasReplica()) {
            $stickyConnection = $primaryFactory->__invoke();
            if (!$stickyConnection instanceof Connection) {
                throw new \InvalidArgumentException('写主连接工厂返回类型非法');
            }
            $stickiness = new WriteStickiness(
                $stickyConnection,
                RoutingDialect::fromDriver($definition->driver),
                $this->deploymentDomain,
                $name,
                $definition->stickySeconds,
                $definition->tablePrefix . 'db_sticky',
            );
        }

        return new RoutedDatabase(
            $definition,
            $primaryFactory,
            $replicaFactory,
            $stickiness,
            $heartbeat,
            new ReplicaSelector(),
            $this->metrics,
        );
    }

    /** @param array<array-key, mixed> $spec */
    private static function pluginDefinition(string $name, array $spec, int $maxLag, int $sticky): ConnectionDefinition
    {
        if (in_array($name, ['default', 'pgsql', 'mysql', 'host'], true)) {
            throw new \InvalidArgumentException('插件连接名占用宿主保留名');
        }
        $owner = $spec['owner'] ?? null;
        $targetKey = $spec['target_key'] ?? null;
        $primary = $spec['primary'] ?? null;
        if (!is_string($owner) || !is_string($targetKey) || !is_array($primary)) {
            throw new \InvalidArgumentException('插件连接 owner、target_key 或写主缺失');
        }
        if (preg_match('/^sand-[a-z0-9][a-z0-9-]{0,62}$/', $owner) !== 1) {
            throw new \InvalidArgumentException('插件连接 owner 必须是 sand- 开头的小写插件名');
        }
        if (preg_match('/^[a-z][a-z0-9_.:-]{0,127}$/', $targetKey) !== 1) {
            throw new \InvalidArgumentException('插件连接 target_key 非法');
        }
        $outbox = $spec['outbox'] ?? 'none';
        $auditSink = $spec['audit_sink'] ?? 'none';
        if ($outbox !== 'none' || $auditSink !== 'none') {
            throw new \InvalidArgumentException('运行期只接通 outbox=none 且 audit_sink=none 的命名连接');
        }
        $slots = self::intRange($spec['connections_per_process'] ?? 1, 1, 64, '插件连接槽位');
        $primaryNormalized = DatabaseConfig::normalize($primary);
        $replicaNormalized = null;
        $replica = $spec['replica'] ?? null;
        if (is_array($replica)) {
            $replicaNormalized = DatabaseConfig::normalize($replica);
        }
        $epoch = $spec['epoch'] ?? null;
        $prefix = $spec['table_prefix'] ?? null;
        if (!is_string($prefix) || $prefix === '') {
            $prefix = str_replace('-', '_', $owner) . '_';
        }

        return new ConnectionDefinition(
            $name,
            $owner,
            $primaryNormalized['driver'],
            $targetKey,
            $primaryNormalized,
            $replicaNormalized,
            'plugin:' . $owner . ':' . $name,
            $slots,
            is_string($epoch) ? $epoch : null,
            $maxLag,
            $sticky,
            $prefix,
        );
    }

    private static function intRange(mixed $value, int $min, int $max, string $label): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \InvalidArgumentException($label . '超出允许范围');
        }

        return $value;
    }
}
