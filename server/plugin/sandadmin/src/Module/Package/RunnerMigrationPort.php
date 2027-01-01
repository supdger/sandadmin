<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationLock;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\RecoveryPointProvider;

/**
 * 正式迁移端口：把插件声明式迁移交给宿主 MigrationRunner 在固定物理会话执行。
 * L3 锁由本端口先取得并传给 Runner；Runner 不提前释放，releaseLock 统一结案并弃用会话。
 */
final class RunnerMigrationPort implements MigrationPort
{
    /** @var array<string, array{conn: Connection, lock: MigrationLock}> */
    private array $locks = [];

    /** @var array<string, string> */
    private array $databaseIdentities = [];

    public function __construct(
        private readonly MigrationConnectionFactory $connectionFactory,
        private readonly RecoveryPointProvider $recoveryPoint,
        private readonly string $actor,
    ) {
    }

    public static function manualRecoveryPoint(string $reference): RecoveryPointProvider
    {
        return new ManualRecoveryPoint($reference);
    }

    /** 当前执行器权威装配的恢复点引用；非法引用会由 Provider 抛错，绝不宽容。 */
    public function recoveryPointReference(): string
    {
        return $this->recoveryPoint->describe();
    }

    public function acquireLock(string $connectionName): void
    {
        if (isset($this->locks[$connectionName])) {
            $this->locks[$connectionName]['lock']->assertOwnership();

            return;
        }
        try {
            $conn = $this->connectionFactory->connect($connectionName);
            MigrationDialect::fromConnection($conn);
            $lock = new MigrationLock($conn);
            $lock->acquire();
            $this->locks[$connectionName] = ['conn' => $conn, 'lock' => $lock];
        } catch (MigrationBusyException $error) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'migrate', [$error->getMessage()], false, $error);
        } catch (LifecycleException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN, 'migrate', [$error->getMessage()], false, $error);
        }
    }

    public function releaseLock(string $connectionName): void
    {
        $held = $this->locks[$connectionName] ?? null;
        if ($held === null) {
            return;
        }
        unset($this->locks[$connectionName]);
        try {
            $held['lock']->release();
        } finally {
            try {
                $held['conn']->close();
            } catch (\Throwable) {
                // release 已负责弃用失败会话；这里只是幂等收尾
            }
        }
    }

    /** @param array<string, mixed> $context */
    public function migrate(
        string $app,
        string $namespace,
        string $pluginPath,
        string $driver,
        array $context = [],
    ): MigrationReceipt {
        $connectionName = is_string($context['connection'] ?? null) ? $context['connection'] : 'default';
        try {
            $this->acquireLock($connectionName);
        } catch (LifecycleException $error) {
            return new MigrationReceipt($namespace, '', $driver, false, [], [], false, false, $error->errorCode, $error->getMessage());
        }
        $held = $this->locks[$connectionName];
        $conn = $held['conn'];
        $versionsBefore = null;
        $runner = null;
        try {
            $dialect = MigrationDialect::fromConnection($conn);
            $migrationDir = $this->resolveMigrationDirectory($pluginPath, $driver, $namespace);
            if ($migrationDir === null) {
                return new MigrationReceipt($namespace, '', $driver, true);
            }
            $catalog = MigrationCatalog::load([$namespace => $migrationDir]);
            $schema = MigrationSchema::fromFile($migrationDir . '/schema-contract.json', $dialect);
            $files = $catalog->forNamespace($namespace);
            if ($files === []) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'migrate', ['migration directory contains no migration files']);
            }
            $sqlProblems = PluginMigrationSqlValidator::forPlugin($app, $dialect)->catalogProblems($catalog);
            if ($sqlProblems !== []) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, 'migrate', $sqlProblems);
            }
            $before = $this->appliedBoundary($schema, $namespace, $conn, $dialect);
            $ledger = new MigrationLedger($conn);
            $versionsBefore = $ledger->exists() ? $this->appliedUpVersions($ledger, $namespace) : [];
            $runner = $this->runner($held, $catalog, $schema);
            $result = $runner->upgrade();
            $afterVersion = $this->highestExecutedVersion($result['executed'], $before);
            $owned = [];
            if ($afterVersion !== null) {
                $owned = $this->ownershipFromSchema(
                    $schema,
                    $namespace,
                    $before,
                    $afterVersion,
                    $app,
                    $connectionName,
                    $this->databaseIdentity($conn, $dialect),
                    is_int($context['request_id'] ?? null) ? (int) $context['request_id'] : null,
                );
            }

            return new MigrationReceipt(
                namespace: $namespace,
                batchId: $result['batch_id'] ?? '',
                driver: $driver,
                succeeded: true,
                appliedVersions: array_map(
                    static fn(array $row): string => $row['version'],
                    $result['executed'],
                ),
                ownedObjects: $owned,
                rolledBack: false,
                unconfirmedResidue: false,
            );
        } catch (\Throwable $error) {
            try {
                $transactionalDdl = MigrationDialect::fromConnection($conn) === MigrationDialect::Postgres;
            } catch (\Throwable) {
                $transactionalDdl = false;
            }
            if ($transactionalDdl && $runner !== null && !self::commitUnknown($error)) {
                try {
                    $this->abortOpenAttempts($runner, $conn, $namespace);
                } catch (\Throwable) {
                    // 意图仍开放，下面的账本读数会据此判为结果不明
                }
            }
            $after = $versionsBefore === null ? null : $this->inspectAppliedMigrations($namespace, $connectionName);
            // 意图先于任何迁移 SQL 落库：账本可读、没有本插件的开放意图且版本未变，说明一条语句都没执行
            $nothingStarted = $after === null || ($after['committed'] !== null && $after['versions'] === $versionsBefore);
            $settled = self::settleFailure($transactionalDdl || $nothingStarted, $error, $versionsBefore, $after);
            $unconfirmed = $settled['unconfirmed'];

            return new MigrationReceipt(
                namespace: $namespace,
                batchId: '',
                driver: $driver,
                succeeded: false,
                appliedVersions: $settled['applied'],
                rolledBack: !$unconfirmed,
                unconfirmedResidue: $unconfirmed,
                errorCode: $unconfirmed
                    ? ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED
                    : ($error instanceof LifecycleException ? $error->errorCode : ErrorCodeRegistry::INTERNAL_ERROR),
                detail: $error->getMessage(),
            );
        }
    }

    /**
     * 迁移失败后的结算：逐份迁移独立提交，事务性 DDL 只回滚失败的那一份。
     * 只有账本可读、本次没有新增已提交版本且提交结果确定时，才允许声称已回滚。
     *
     * @param bool $transactionalDdl 失败的语句已随事务回滚，或可确认从未执行
     * @param list<string>|null $versionsBefore 执行前账本已应用版本；null 表示尚未开始执行任何迁移
     * @param array{committed: ?bool, versions: list<string>, problems: list<string>}|null $after 失败后经独立连接读到的账本
     * @return array{applied: list<string>, unconfirmed: bool}
     */
    public static function settleFailure(bool $transactionalDdl, \Throwable $error, ?array $versionsBefore, ?array $after): array
    {
        $readable = $after === null || $after['committed'] !== null;
        $applied = $versionsBefore === null || $after === null
            ? []
            : array_values(array_diff($after['versions'], $versionsBefore));

        return [
            'applied' => $applied,
            'unconfirmed' => !$transactionalDdl || self::commitUnknown($error) || !$readable || $applied !== [],
        ];
    }

    private static function commitUnknown(\Throwable $error): bool
    {
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof MigrationFailedException && $cause->commitUnknown) {
                return true;
            }
        }

        return false;
    }

    /**
     * 迁移前后各取一次：同一个库里多出来的版本才是本次操作提交的，历史版本不算。
     *
     * @return ?array{database: string, versions: list<string>} 读不出时返回 null
     */
    public function migrationBoundary(string $namespace, string $connectionName): ?array
    {
        try {
            $conn = $this->connectionFor($connectionName);
            $dialect = MigrationDialect::fromConnection($conn);
            self::pinSchema($conn, $dialect);
            $ledger = new MigrationLedger($conn);

            return [
                'database' => $this->databaseIdentity($conn, $dialect),
                'versions' => $ledger->exists() ? $this->appliedUpVersions($ledger, $namespace) : [],
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 同一个库里比迁移前多出版本才算本次提交；任何一侧读不出或换了库都按已提交处理。
     *
     * @param ?array{database: string, versions: list<string>} $current
     */
    public static function hasAdvanced(mixed $before, ?array $current): bool
    {
        $known = is_array($before) && is_array($before['versions'] ?? null) ? $before['versions'] : null;
        if ($current === null || $known === null || $current['database'] !== ($before['database'] ?? null)) {
            return true;
        }

        return array_filter($current['versions'], static fn (string $version): bool => !in_array($version, $known, true)) !== [];
    }

    /** 账本固定在 public；连接角色自带的 search_path 不能把它指到别的模式。 */
    private static function pinSchema(Connection $conn, MigrationDialect $dialect): void
    {
        if ($dialect === MigrationDialect::Postgres) {
            $conn->executeStatement('SET search_path TO public');
        }
    }

    /**
     * 恢复时为中断留下的开放意图结案；须先持有该连接的迁移锁。
     * 结构与账本都停在原边界的才撤销；MySQL 的 DDL 先于账本提交，结构已到终态的补记账。
     * 两者都证明不了时抛错，意图保持开放。
     */
    public function settleAttempts(string $namespace, string $pluginPath, string $connectionName): void
    {
        $this->acquireLock($connectionName);
        $held = $this->locks[$connectionName];
        $dialect = MigrationDialect::fromConnection($held['conn']);
        $migrationDir = $this->resolveMigrationDirectory($pluginPath, $dialect === MigrationDialect::Postgres ? 'pgsql' : 'mysql', $namespace);
        if ($migrationDir === null) {
            return;
        }
        $runner = $this->runner($held, MigrationCatalog::load([$namespace => $migrationDir]), MigrationSchema::fromFile($migrationDir . '/schema-contract.json', $dialect));
        try {
            $this->abortOpenAttempts($runner, $held['conn'], $namespace);
        } catch (MigrationException $error) {
            if ($dialect !== MigrationDialect::Mysql) {
                throw $error;
            }
            foreach ((new MigrationJournal($held['conn']))->openAttempts() as $attempt) {
                if ($attempt->namespace === $namespace) {
                    $runner->reconcile($attempt->id, 'finalize', 'package-ops-terminal-' . $attempt->id);
                }
            }
        }
    }

    /** 结案前由 Runner 核对账本与实际结构都停在原边界，对不上即抛错并保留意图。 */
    private function abortOpenAttempts(MigrationRunner $runner, Connection $conn, string $namespace): void
    {
        foreach ((new MigrationJournal($conn))->openAttempts() as $attempt) {
            if ($attempt->namespace === $namespace) {
                $runner->reconcile($attempt->id, 'abort', 'package-ops-rolled-back-' . $attempt->id);
            }
        }
    }

    /** @param array{conn: Connection, lock: MigrationLock} $held */
    private function runner(array $held, MigrationCatalog $catalog, MigrationSchema $schema): MigrationRunner
    {
        return new MigrationRunner(
            $held['conn'],
            $catalog,
            $this->recoveryPoint,
            $this->actor,
            $schema,
            MigrationDownPolicy::production(),
            null,
            $held['lock'],
            false,
        );
    }

    /** @return list<string> */
    private function appliedUpVersions(MigrationLedger $ledger, string $namespace): array
    {
        $versions = [];
        foreach ($ledger->rows() as $row) {
            if ($row->namespace === $namespace && $row->direction === 'up' && $row->status === 'applied') {
                $versions[] = $row->version;
            }
        }

        return $versions;
    }

    /**
     * 恢复核对用的权威迁移账本读数；连接或账本不可判定，或该命名空间还有未结案意图时
     * committed=null：MySQL 的 DDL 可能已提交而账本还没来得及写，绝不猜成可回滚。
     *
     * @return array{committed: ?bool, versions: list<string>, problems: list<string>}
     */
    public function inspectAppliedMigrations(string $namespace, string $connectionName = 'default'): array
    {
        try {
            $conn = $this->connectionFactory->connect($connectionName);
            try {
                self::pinSchema($conn, MigrationDialect::fromConnection($conn));
                $versions = $this->appliedUpVersions(new MigrationLedger($conn), $namespace);
                $open = [];
                foreach ((new MigrationJournal($conn))->openAttempts() as $attempt) {
                    if ($attempt->namespace === $namespace) {
                        $open[] = 'migration attempt still open: ' . $attempt->id . ' ' . $attempt->version . ' ' . $attempt->state;
                    }
                }
                if ($open !== []) {
                    return ['committed' => null, 'versions' => $versions, 'problems' => $open];
                }

                return ['committed' => $versions !== [], 'versions' => $versions, 'problems' => []];
            } finally {
                try {
                    $conn->close();
                } catch (\Throwable) {
                    // 只读核对连接关闭失败不影响账本读数
                }
            }
        } catch (\Throwable $error) {
            return ['committed' => null, 'versions' => [], 'problems' => [$error->getMessage()]];
        }
    }

    /** @param list<OwnershipRecord> $entries */
    public function verifyOwnership(string $app, string $databaseIdentity, array $entries): array
    {
        $problems = [];
        $missing = [];
        foreach ($entries as $entry) {
            if (!$this->validObjectRecord($entry)) {
                $problems[] = 'ownership record database/schema/type/object name is invalid or incomplete: ' . $entry->objectName;
                continue;
            }
            if ($entry->databaseIdentity !== $databaseIdentity || !$this->databaseIdentityMatches($entry)) {
                $problems[] = 'ownership database identity does not match current connection or approval: ' . $entry->objectName;
                continue;
            }
            if (!$this->objectExists($entry)) {
                $missing[] = $entry->objectName;
            }
        }

        return [
            'verified' => $problems === [] && $missing === [],
            'unconfirmed' => false,
            'missing' => $missing,
            'problems' => $problems,
        ];
    }

    public function dropOwnedObject(OwnershipRecord $entry): bool
    {
        if (!$this->validObjectRecord($entry) || !$this->objectExists($entry)) {
            return false;
        }
        $conn = $this->connectionFor($entry->connectionName);
        $dialect = MigrationDialect::fromConnection($conn);
        $schema = $this->quoteIdentifier($entry->schemaName, $dialect);
        $name = $this->quoteIdentifier($entry->objectName, $dialect);
        try {
            if ($entry->objectType === 'table') {
                $conn->executeStatement('DROP TABLE ' . $schema . '.' . $name);
            } elseif ($entry->objectType === 'view') {
                $conn->executeStatement('DROP VIEW ' . $schema . '.' . $name);
            } elseif ($entry->objectType === 'sequence' && $dialect === MigrationDialect::Postgres) {
                $conn->executeStatement('DROP SEQUENCE ' . $schema . '.' . $name);
            } else {
                return false;
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function pluginManifest(string $pluginPath): array
    {
        $raw = is_file($pluginPath . '/manifest.json') ? file_get_contents($pluginPath . '/manifest.json') : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'migrate', ['plugin manifest is missing or unreadable']);
        }
        $manifest = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $manifest[$key] = $value;
            }
        }

        return $manifest;
    }

    private function resolveMigrationDirectory(string $pluginPath, string $driver, string $namespace): ?string
    {
        $manifest = $this->pluginManifest($pluginPath);
        $migrations = $manifest['migrations'] ?? null;
        if (($migrations === null || $migrations === []) && !is_dir($pluginPath . '/database/migrations')) {
            return null;
        }
        // 写错的声明或没声明的迁移文件都不能当作「没有迁移」跳过
        if (!is_array($migrations) || $migrations === []) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'migrate', ['migration declaration is invalid or missing while migration files exist']);
        }
        if (is_string($migrations['namespace'] ?? null) && $migrations['namespace'] !== $namespace) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'migrate', ['migration namespace does not match manifest declaration']);
        }
        $directories = is_array($migrations['directories'] ?? null) ? $migrations['directories'] : [];
        $dialectKey = $driver === 'pgsql' ? 'pgsql' : 'mysql';
        $candidates = [];
        foreach ([$dialectKey, $driver === 'pgsql' ? 'postgres' : 'mysql', 'default'] as $key) {
            $item = $directories[$key] ?? null;
            if (is_string($item)) {
                $candidates[] = $item;
            } elseif (is_array($item)) {
                foreach ($item as $one) {
                    if (is_string($one)) {
                        $candidates[] = $one;
                    }
                }
            }
        }
        foreach ($candidates as $relative) {
            $dir = $pluginPath . '/' . trim(str_replace('\\', '/', $relative), '/');
            if (!is_dir($dir) || !is_file($dir . '/schema-contract.json')) {
                continue;
            }
            // 软链接或 .. 会把执行的 SQL 指到签名载荷之外
            $root = realpath($pluginPath);
            if ($root === false || realpath($dir) !== $root . '/' . trim(str_replace('\\', '/', $relative), '/')) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, 'migrate', ['migration directory must be a real path inside the plugin']);
            }

            return $dir;
        }

        throw new LifecycleException(
            ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID,
            'migrate',
            ['manifest declares migrations but dialect directory or schema-contract.json is missing'],
        );
    }

    private function appliedBoundary(MigrationSchema $schema, string $namespace, Connection $conn, MigrationDialect $dialect): string
    {
        // 结构清单要求 0000 空边界；正式账本由 Runner 自己核验。所有权差异只需上一已执行版本，
        // 这里复用账本读取器，读不到时按 0000，让 Runner 的一致性检查继续兜底。
        try {
            $highest = '0000';
            foreach ((new MigrationLedger($conn))->rows() as $row) {
                if ($row->namespace === $namespace && $row->status === 'applied' && strcmp($row->version, $highest) > 0) {
                    $highest = $row->version;
                }
            }

            return $highest;
        } catch (\Throwable) {
            // 账本尚未创建时首批迁移从 0000 开始
        }

        return '0000';
    }

    /** @param list<array{namespace: string, version: string, execution_ms: int}> $executed */
    private function highestExecutedVersion(array $executed, string $before): ?string
    {
        $highest = $before;
        foreach ($executed as $row) {
            if (strcmp($row['version'], $highest) > 0) {
                $highest = $row['version'];
            }
        }

        return $highest !== $before ? $highest : null;
    }

    /**
     * @return list<OwnershipRecord>
     */
    private function ownershipFromSchema(
        MigrationSchema $schema,
        string $namespace,
        string $before,
        string $after,
        string $app,
        string $connectionName,
        string $databaseIdentity,
        ?int $requestId,
    ): array {
        $beforeObjects = $schema->expectedObjects($namespace, $before);
        $afterObjects = $schema->expectedObjects($namespace, $after);
        $created = [];
        foreach ($afterObjects as $key => $definition) {
            if (!array_key_exists($key, $beforeObjects)) {
                $created[$key] = $definition;
            }
        }
        $records = [];
        foreach ($created as $key => $definition) {
            $parsed = $this->parseObjectKey($key);
            if ($parsed === null) {
                continue;
            }
            [$type, $schemaName, $objectName] = $parsed;
            $encoded = json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $records[] = new OwnershipRecord(
                pluginCode: $app,
                connectionName: $connectionName,
                databaseIdentity: $databaseIdentity,
                schemaName: $schemaName,
                objectType: $type,
                objectName: $objectName,
                migrationNamespace: $namespace,
                migrationVersion: $after,
                definitionHash: hash('sha256', is_string($encoded) ? $encoded : ''),
                createdRequestId: $requestId,
                ownershipState: OwnershipRecord::STATE_ACTIVE,
            );
        }

        return $records;
    }

    /** @return array{string, string, string}|null */
    private function parseObjectKey(string $key): ?array
    {
        if (preg_match('/^(table|view|sequence|index):([^.]+)\.(.+)$/', $key, $match) !== 1) {
            return null;
        }

        return [$match[1], $match[2], $match[3]];
    }

    private function databaseIdentity(Connection $conn, MigrationDialect $dialect): string
    {
        $key = spl_object_hash($conn);
        if (isset($this->databaseIdentities[$key])) {
            return $this->databaseIdentities[$key];
        }
        $target = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $dialect->value . ':' . $target['server_id'] . ':' . $target['database'] . ':' . $target['schema'];
        $this->databaseIdentities[$key] = $identity;

        return $identity;
    }

    private function databaseIdentityMatches(OwnershipRecord $entry): bool
    {
        try {
            $conn = $this->connectionFor($entry->connectionName);
            $dialect = MigrationDialect::fromConnection($conn);

            return hash_equals($this->databaseIdentity($conn, $dialect), $entry->databaseIdentity);
        } catch (\Throwable) {
            return false;
        }
    }

    private function connectionFor(string $connectionName): Connection
    {
        $this->acquireLock($connectionName);

        return $this->locks[$connectionName]['conn'];
    }

    private function validObjectRecord(OwnershipRecord $entry): bool
    {
        foreach ([$entry->databaseIdentity, $entry->schemaName, $entry->objectType, $entry->objectName] as $value) {
            if (trim($value) === '') {
                return false;
            }
        }

        return in_array($entry->objectType, ['table', 'view', 'sequence', 'index'], true)
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $entry->schemaName) === 1
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $entry->objectName) === 1;
    }

    private function objectExists(OwnershipRecord $entry): bool
    {
        try {
            $conn = $this->connectionFor($entry->connectionName);
            $dialect = MigrationDialect::fromConnection($conn);
            if ($dialect === MigrationDialect::Postgres) {
                $qualified = $this->quoteLiteral($entry->schemaName . '.' . $entry->objectName);
                $found = $conn->fetchOne('SELECT to_regclass(' . $qualified . ')');

                return is_string($found) && $found !== '';
            }
            if ($entry->objectType === 'index') {
                $found = $conn->fetchOne(
                    'SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = ? AND index_name = ?',
                    [$entry->schemaName, $entry->objectName],
                );
            } else {
                $found = $conn->fetchOne(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
                    [$entry->schemaName, $entry->objectName],
                );
            }

            return is_numeric($found) && (int) $found > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    private function quoteIdentifier(string $identifier, MigrationDialect $dialect = MigrationDialect::Postgres): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) !== 1) {
            throw new LifecycleException(ErrorCodeRegistry::PLUGIN_OWNERSHIP_VIOLATION, 'ownership', ['invalid database object identifier']);
        }

        return $dialect === MigrationDialect::Mysql
            ? '`' . $identifier . '`'
            : '"' . $identifier . '"';
    }

    private function quoteLiteral(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
