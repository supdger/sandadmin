<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/**
 * 一个逻辑连接的不可变拓扑规格。配置数组只留在进程内存，不写入构建产物或日志。
 *
 * @phpstan-import-type Normalized from DatabaseConfig
 */
final readonly class ConnectionDefinition
{
    /**
     * @phpstan-param Normalized $primary
     * @phpstan-param Normalized|null $replica
     */
    public function __construct(
        public string $logicalName,
        public string $owner,
        public string $driver,
        public string $targetKey,
        public array $primary,
        public ?array $replica,
        public string $migrationNamespace,
        public int $slotLimit,
        public ?string $epoch,
        public int $maxLagSeconds,
        public int $stickySeconds,
        public string $tablePrefix,
    ) {
        if ($logicalName === '' || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $logicalName) !== 1) {
            throw new \InvalidArgumentException('逻辑连接名非法');
        }
        if ($owner === '' || strlen($owner) > 64 || preg_match('/^[a-z][a-z0-9-]{0,63}$/', $owner) !== 1) {
            throw new \InvalidArgumentException('连接所有者名非法');
        }
        if ($targetKey === '' || strlen($targetKey) > 128 || preg_match('/^[a-z][a-z0-9_.:-]{0,127}$/', $targetKey) !== 1) {
            throw new \InvalidArgumentException('连接目标键非法');
        }
        if ($migrationNamespace === '' || strlen($migrationNamespace) > 128) {
            throw new \InvalidArgumentException('连接迁移命名空间非法');
        }
        if (!in_array($driver, ['pdo_mysql', 'pdo_pgsql'], true)) {
            throw new \InvalidArgumentException('数据库驱动非法');
        }
        if ($slotLimit < 1) {
            throw new \InvalidArgumentException('连接槽位上限非法');
        }
        if ($maxLagSeconds < 5 || $maxLagSeconds > 30) {
            throw new \InvalidArgumentException('副本延迟阈值必须在 5 到 30 秒之间');
        }
        if ($stickySeconds < 5 || $stickySeconds > 120 || $stickySeconds < $maxLagSeconds + 5) {
            throw new \InvalidArgumentException('写后读粘滞窗口必须覆盖副本延迟阈值');
        }
        if ($tablePrefix === '' || preg_match('/^[a-z][a-z0-9_]*_$/', $tablePrefix) !== 1) {
            throw new \InvalidArgumentException('连接表前缀非法');
        }
        if ($replica !== null) {
            if ($epoch === null || preg_match('/^[0-9a-f]{32}$/', $epoch) !== 1) {
                throw new \InvalidArgumentException('配置副本时必须提供 32 位小写十六进制拓扑代次');
            }
            if ($replica['driver'] !== $primary['driver'] || $replica['dbname'] !== $primary['dbname']) {
                throw new \InvalidArgumentException('副本必须与写主使用同驱动和同逻辑库名');
            }
            if ($this->endpointKey($replica) === $this->endpointKey($primary)) {
                throw new \InvalidArgumentException('副本必须使用独立端点');
            }
        }
    }

    public function hasReplica(): bool
    {
        return $this->replica !== null;
    }

    public function actualSlots(): int
    {
        return $this->replica === null ? 1 : 2;
    }

    /** @phpstan-param Normalized $target */
    public function endpointKey(array $target): string
    {
        return $target['driver'] . '|' . strtolower($target['host']) . '|' . $target['port'] . '|' . $target['dbname'];
    }

    public function primaryTargetKey(): string
    {
        return $this->endpointKey($this->primary);
    }

    public function replicaTargetKey(): ?string
    {
        return $this->replica === null ? null : $this->endpointKey($this->replica);
    }

    /** 目标摘要只放不可逆散列，不泄露用户名、密码或 DSN。 */
    public function targetDigest(): string
    {
        return hash('sha256', $this->logicalName . '|' . $this->primaryTargetKey());
    }
}
