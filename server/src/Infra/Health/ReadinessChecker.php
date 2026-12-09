<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

use Closure;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Migration\LedgerConsistency;
use Sandadmin\Infra\Migration\LedgerRow;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationLedger;

/**
 * 就绪检查装配与聚合。数据库/Redis/迁移各自独立判定后取 AND；
 * Redis 只有在缓存、会话或限流配置真实选择 redis 驱动时才参与检查。
 */
final class ReadinessChecker
{
    /** @var Closure(): bool */
    private readonly Closure $databaseProbe;

    /** @var Closure(): array{ok: bool, applied: int, pending: int, current: ?string, expected: ?string} */
    private readonly Closure $migrationProbe;

    /** @var Closure(): bool|null null 表示本部署未启用 Redis */
    private readonly ?Closure $redisProbe;

    /** @var Closure(): string */
    private readonly Closure $replicaProbe;

    /**
     * @param callable(): bool $databaseProbe
     * @param callable(): array{ok: bool, applied: int, pending: int, current: ?string, expected: ?string} $migrationProbe
     * @param callable(): bool|null $redisProbe
     * @param callable(): string|null $replicaProbe
     */
    public function __construct(callable $databaseProbe, callable $migrationProbe, ?callable $redisProbe, ?callable $replicaProbe = null)
    {
        $this->databaseProbe = Closure::fromCallable($databaseProbe);
        $this->migrationProbe = Closure::fromCallable($migrationProbe);
        $this->redisProbe = $redisProbe === null ? null : Closure::fromCallable($redisProbe);
        $this->replicaProbe = $replicaProbe === null ? static fn (): string => 'not_configured' : Closure::fromCallable($replicaProbe);
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config') || !function_exists('base_path')) {
            return null;
        }
        try {
            $database = ProcessDatabase::fromWebman();
            if (!$database instanceof ProcessDatabase) {
                return null;
            }
            $catalog = self::loadHostCatalog($database);

            return new self(
                static function () use ($database): bool {
                    try {
                        return self::isDatabaseWritable($database);
                    } catch (\Throwable) {
                        return false;
                    }
                },
                static function () use ($database, $catalog): array {
                    return self::migrationStatus($database, $catalog);
                },
                self::redisProbe(),
                self::replicaProbe(),
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** 真实部署配置决定是否检查 Redis；redis.php 文件存在不等于启用。 */
    public static function redisEnabled(mixed $cacheDefault, mixed $thinkCacheDefault, mixed $sessionType, mixed $rateLimitDriver): bool
    {
        return $cacheDefault === 'redis'
            || $thinkCacheDefault === 'redis'
            || $rateLimitDriver === 'redis'
            || in_array($sessionType, ['redis', 'redis_cluster'], true);
    }

    /** 数据库就绪不只是能连上；热备或只读事务状态不能让写路径继续接流量。 */
    public static function isDatabaseWritable(ProcessDatabase $database): bool
    {
        $sql = $database->isMysql()
            ? 'SELECT CASE WHEN @@global.read_only = 1 OR @@global.super_read_only = 1'
                . ' OR @@session.transaction_read_only = 1 THEN 0 ELSE 1 END'
            : "SELECT CASE WHEN pg_is_in_recovery() OR current_setting('transaction_read_only') = 'on' THEN 0 ELSE 1 END";
        $value = $database->dbal()->fetchOne($sql);

        return $value === 1 || $value === '1';
    }

    /** MySQL 对等迁移在 migrations/mysql 子目录；目录选择必须跟随真实连接平台。 */
    public static function loadHostCatalog(ProcessDatabase $database): MigrationCatalog
    {
        $baseDir = base_path() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $dir = MigrationCommand::resolveMigrationsDir($baseDir, MigrationDialect::fromConnection($database->dbal()));

        return MigrationCatalog::load(['host' => $dir]);
    }

    public function check(): ReadinessReport
    {
        $database = false;
        try {
            $database = ($this->databaseProbe)() === true;
        } catch (\Throwable) {
            $database = false;
        }

        $migration = ['ok' => false, 'applied' => 0, 'pending' => 0, 'current' => null, 'expected' => null];
        if ($database) {
            try {
                $migration = ($this->migrationProbe)();
            } catch (\Throwable) {
                $migration = ['ok' => false, 'applied' => 0, 'pending' => 0, 'current' => null, 'expected' => null];
            }
        }

        $redis = null;
        if ($this->redisProbe instanceof Closure) {
            try {
                $redis = ($this->redisProbe)() === true;
            } catch (\Throwable) {
                $redis = false;
            }
        }

        $replica = 'not_configured';
        try {
            $candidate = ($this->replicaProbe)();
            if (in_array($candidate, ['not_configured', 'ok', 'degraded'], true)) {
                $replica = $candidate;
            }
        } catch (\Throwable) {
            $replica = 'degraded';
        }

        return new ReadinessReport(
            $database,
            $redis,
            $migration['ok'] === true,
            max(0, (int) $migration['applied']),
            max(0, (int) $migration['pending']),
            is_string($migration['current']) ? $migration['current'] : null,
            is_string($migration['expected']) ? $migration['expected'] : null,
            $replica,
        );
    }

    /**
     * 宿主迁移版本就绪：账本形状/校验和/序列无违例，且目录中每个版本
     * 都有 direction=up、status=applied 的账本行。
     *
     * @return array{ok: bool, applied: int, pending: int, current: ?string, expected: ?string}
     */
    public static function migrationStatus(ProcessDatabase $database, MigrationCatalog $catalog): array
    {
        $files = $catalog->forNamespace('host');
        $rows = array_values(array_filter(
            (new MigrationLedger($database->dbal()))->rows(),
            static fn (LedgerRow $row): bool => $row->namespace === 'host',
        ));
        $consistent = LedgerConsistency::problems($files, $rows) === [];
        $rowsByVersion = [];
        foreach ($rows as $row) {
            $rowsByVersion[$row->version] = $row;
        }
        $applied = 0;
        $pending = 0;
        $current = null;
        $expected = null;
        foreach ($files as $file) {
            $expected = $file->version;
            $row = $rowsByVersion[$file->version] ?? null;
            if ($row instanceof LedgerRow && $row->direction === 'up' && $row->status === 'applied') {
                $applied++;
                $current = $file->version;
            } else {
                $pending++;
            }
        }

        return [
            'ok' => $consistent && $pending === 0,
            'applied' => $applied,
            'pending' => $pending,
            'current' => $current,
            'expected' => $expected,
        ];
    }


    /** 副本降级只观测不否决 ready；未配置显式 not_configured。 */
    private static function replicaProbe(): Closure
    {
        return static function (): string {
            $registry = \Sandadmin\Infra\Db\ConnectionRegistry::fromWebman();
            if (!$registry instanceof \Sandadmin\Infra\Db\ConnectionRegistry) {
                return 'not_configured';
            }
            $definition = $registry->definitions()['host'] ?? null;
            if (!$definition instanceof \Sandadmin\Infra\Db\ConnectionDefinition || !$definition->hasReplica()) {
                return 'not_configured';
            }

            return $registry->host()->heartbeat()->eligible() ? 'ok' : 'degraded';
        };
    }

    /** @return (Closure(): bool)|null */
    private static function redisProbe(): ?Closure
    {
        $enabled = self::redisEnabled(
            config('cache.default'),
            config('think-cache.default'),
            config('session.type'),
            config('rate_limit.driver'),
        );
        if (!$enabled) {
            return null;
        }

        return static function (): bool {
            if (!class_exists(\support\Redis::class)) {
                return false;
            }
            try {
                \support\Redis::connection()->command('ping');

                return true;
            } catch (\Throwable) {
                return false;
            }
        };
    }
}
