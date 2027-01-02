<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationJournal;
use Sandadmin\Infra\Migration\MigrationLedger;
use Sandadmin\Infra\Migration\MigrationLock;

/**
 * 正式迁移端口。1.0 没有给插件登记受限的独立账号，用宿主账号执行插件 SQL 等于交出整个宿主库，
 * 因此这里不执行任何插件迁移：带迁移的插件一律拒绝，恢复时只读迁移账本核对现场。
 */
final class RunnerMigrationPort implements MigrationPort
{
    /** @var array<string, array{conn: Connection, lock: MigrationLock}> */
    private array $locks = [];

    /** @var array<string, string> */
    private array $databaseIdentities = [];

    public function __construct(private readonly MigrationConnectionFactory $connectionFactory)
    {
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

    /**
     * 安装包在检查阶段就会因为带迁移被拒；这里是最后一道闸，清单读不出时同样不放行。
     *
     * @param array<string, mixed> $context
     */
    public function migrate(
        string $app,
        string $namespace,
        string $pluginPath,
        string $driver,
        array $context = [],
    ): MigrationReceipt {
        $raw = is_file($pluginPath . '/manifest.json') ? file_get_contents($pluginPath . '/manifest.json') : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($manifest) && empty($manifest['migrations']) && !file_exists($pluginPath . '/database/migrations')) {
            return new MigrationReceipt($namespace, '', $driver, true);
        }

        return new MigrationReceipt(
            namespace: $namespace,
            batchId: '',
            driver: $driver,
            succeeded: false,
            rolledBack: true,
            errorCode: ErrorCodeRegistry::PLUGIN_MIGRATIONS_FORBIDDEN,
            detail: PackageText::message('archive_migrations_unsupported', ['subject' => $app]),
        );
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
