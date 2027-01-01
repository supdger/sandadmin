<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Health;

use Closure;
use Sandadmin\Contract\HostGeneration;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseControl;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Migration\LedgerConsistency;
use Sandadmin\Infra\Migration\LedgerRow;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationRetirement;
use Sandadmin\Infra\Migration\RetiredMigrationManifest;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeRuntime;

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

    /** @var Closure(): bool */
    private readonly Closure $idGeneratorProbe;

    /** @var Closure(): bool|null null 表示未启用运行预算就绪探针 */
    private readonly ?Closure $budgetProbe;

    /**
     * @param callable(): bool $databaseProbe
     * @param callable(): array{ok: bool, applied: int, pending: int, current: ?string, expected: ?string} $migrationProbe
     * @param callable(): bool|null $redisProbe
     * @param callable(): bool|null $idGeneratorProbe 测试注入；空读当前 worker 的唯一发号许可
     * @param callable(): bool|null $budgetProbe 可选连接预算与装配就绪探针
     */
    public function __construct(
        callable $databaseProbe,
        callable $migrationProbe,
        ?callable $redisProbe,
        ?callable $idGeneratorProbe = null,
        ?callable $budgetProbe = null,
    ) {
        $this->databaseProbe = Closure::fromCallable($databaseProbe);
        $this->migrationProbe = Closure::fromCallable($migrationProbe);
        $this->redisProbe = $redisProbe === null ? null : Closure::fromCallable($redisProbe);
        $this->idGeneratorProbe = $idGeneratorProbe === null ? self::defaultIdGeneratorReady(...) : Closure::fromCallable($idGeneratorProbe);
        $this->budgetProbe = $budgetProbe === null ? null : Closure::fromCallable($budgetProbe);
    }

    /** 发号许可与存量编号策略作为同一组运行依赖同步校验，缺一即未就绪。 */
    private static function defaultIdGeneratorReady(): bool
    {
        return SnowflakeRuntime::isReady() && LegacyIdPolicy::isReady();
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config') || !function_exists('base_path')) {
            return null;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return null;
            }
            $database = $registry->hostDatabase();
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
                null,
                static function () use ($database, $registry): bool {
                    return self::connectionBudgetReady($database, $registry);
                },
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** 就绪探针复算数据库 max_connections 红线；装配账本越界或预算文件缺失都按未就绪。 */
    private static function connectionBudgetReady(ProcessDatabase $database, ConnectionRegistry $registry): bool
    {
        try {
            $driver = $database->pdo()->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql' ? 'SELECT @@max_connections' : 'SHOW max_connections';
            $statement = DatabaseControl::query($database->pdo(), $sql);
            $maxConnections = $statement instanceof \PDOStatement ? $statement->fetchColumn() : null;
            if (!is_numeric($maxConnections) || (int) $maxConnections < 1) {
                return false;
            }
            $budgetFile = HostGeneration::path(
                'server/plugin/sandadmin/config/connection-budget.generated.json',
                base_path() . '/plugin/sandadmin/config/connection-budget.generated.json',
            );
            $report = ConnectionBudget::evaluateFile($budgetFile, self::configuredProcessCount(), (int) $maxConnections);
            $budget = $registry->connectionBudget();

            return $report['ok'] && $budget->active() <= $budget->capacity();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function configuredProcessCount(): int
    {
        $total = 0;
        foreach ([config('process', []), config('plugin.sandadmin.process', [])] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $process) {
                if (!is_array($process) || !isset($process['handler'])) {
                    continue;
                }
                $count = $process['count'] ?? 1;
                $total += is_int($count) && $count > 0 ? $count : 1;
            }
        }

        return max(1, $total);
    }

    /** 真实部署配置决定是否检查 Redis；redis.php 文件存在不等于启用。 */
    public static function redisEnabled(mixed $cacheDefault, mixed $sessionType, mixed $rateLimitDriver): bool
    {
        return $cacheDefault === 'redis'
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
        $baseDir = base_path() . DIRECTORY_SEPARATOR . 'plugin' . DIRECTORY_SEPARATOR . 'sandadmin' . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $dialect = MigrationDialect::fromConnection($database->dbal());
        $dir = MigrationCommand::resolveMigrationsDir($baseDir, $dialect);
        $retiredRangeMap = [];
        if (RetiredMigrationManifest::directoryNeedsManifest($dir)) {
            $retiredRangeMap['host'] = RetiredMigrationManifest::loadForDirectory($dir, $dialect)->ranges();
        }

        return MigrationCatalog::load(['host' => $dir], $retiredRangeMap);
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

        $idGenerator = false;
        try {
            $idGenerator = ($this->idGeneratorProbe)() === true;
        } catch (\Throwable) {
            $idGenerator = false;
        }

        $runtimeBudget = null;
        if ($this->budgetProbe instanceof Closure) {
            try {
                $runtimeBudget = ($this->budgetProbe)() === true;
            } catch (\Throwable) {
                $runtimeBudget = false;
            }
        }

        return new ReadinessReport(
            $database,
            $redis,
            $migration['ok'] === true,
            max(0, (int) $migration['applied']),
            max(0, (int) $migration['pending']),
            is_string($migration['current']) ? $migration['current'] : null,
            is_string($migration['expected']) ? $migration['expected'] : null,
            $idGenerator,
            $runtimeBudget,
        );
    }

    /**
     * 宿主迁移版本就绪：账本形状/校验和/序列无违例，且目录中每个未退役版本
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
        $consistent = LedgerConsistency::problemsForNamespace(
            'host',
            $files,
            $rows,
            $catalog->retiredRangesForNamespace('host'),
        ) === [];
        $activeFiles = MigrationRetirement::sequence($files);
        $rowsByVersion = [];
        foreach ($rows as $row) {
            $rowsByVersion[$row->version] = $row;
        }
        $applied = 0;
        $pending = 0;
        $current = null;
        $expected = null;
        foreach ($activeFiles as $file) {
            $expected = $file->version;
            $row = $rowsByVersion[$file->version] ?? null;
            if ($row instanceof LedgerRow && $row->direction === 'up' && $row->status === 'applied') {
                $applied++;
                $current = $file->version;
            } else {
                $pending++;
            }
        }

        $open = self::openMigrationAttempts($database);

        return [
            'ok' => $consistent && $pending === 0 && $open === 0,
            'applied' => $applied,
            'pending' => $pending,
            'current' => $current,
            'expected' => $expected,
        ];
    }

    /** 迁移意图表存在时只读统计开放槽；表缺失说明本目标尚未进入新迁移协议，按零开放处理。 */
    private static function openMigrationAttempts(ProcessDatabase $database): int
    {
        try {
            $dbal = $database->dbal();
            $dialect = MigrationDialect::fromConnection($dbal);
            if ($dialect === MigrationDialect::Postgres) {
                $exists = $dbal->fetchOne("SELECT to_regclass('sand_system_migration_attempt')");
                if (!is_string($exists) || $exists === '') {
                    return 0;
                }
            } else {
                $exists = $dbal->fetchOne('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['sand_system_migration_attempt']);
                if (!is_numeric($exists) || (int) $exists === 0) {
                    return 0;
                }
            }
            $count = $dbal->fetchOne('SELECT COUNT(*) FROM sand_system_migration_attempt WHERE open_slot = 1');

            return is_numeric($count) ? max(0, (int) $count) : 1;
        } catch (\Throwable) {
            return 1;
        }
    }

    /** @return (Closure(): bool)|null */
    private static function redisProbe(): ?Closure
    {
        $enabled = self::redisEnabled(
            config('plugin.sandadmin.cache.default'),
            config('session.type'),
            config('plugin.sandadmin.rate_limit.driver'),
        );
        if (!$enabled) {
            return null;
        }

        return static function (): bool {
            if (!class_exists(\support\Redis::class)) {
                return false;
            }
            // 分角色探测：cache/session/lock 物理实例各自独立故障，任一启用的
            // 角色不通即未就绪；角色连接缺失时回落 default（开发单机口径）
            $roles = [];
            foreach (['cache', 'session', 'lock'] as $role) {
                if (is_array(config('redis.' . $role))) {
                    $roles[] = $role;
                }
            }
            if ($roles === []) {
                $roles[] = 'default';
            }
            try {
                foreach (array_unique($roles) as $role) {
                    \support\Redis::connection($role)->command('ping');
                }

                return true;
            } catch (\Throwable) {
                return false;
            }
        };
    }
}
