<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\MigrationTarget;

/**
 * 用目标数据库连接执行插件迁移。这里只挑选包内对应方言目录并交给统一
 * MigrationRunner；恢复点、迁移锁、意图账本、结构核验全部沿用宿主口径。
 */
final class DbalMigrationExecutor implements PluginMigrationExecutor
{
    private ?MigrationDialect $dialect = null;

    /**
     * @param (\Closure(string, string): MigrationTarget)|null $targetResolver 按命名空间与迁移目录给出已登记的插件迁移目标；
     *                                                                         缺省表示没有登记，带迁移的包一律拒绝，不借用宿主连接身份
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly string $recoveryPoint,
        private readonly string $actor,
        private readonly ?\Closure $targetResolver = null,
    ) {
    }

    /** @return list<string> */
    public function preflight(PluginPackageManifest $manifest): array
    {
        $decl = $manifest->migrations;
        if ($decl === null) {
            return [];
        }
        $problems = [];
        if ($this->targetResolver === null) {
            $problems[] = PackageText::message('migration_target_unregistered');
        }
        if (!ManualRecoveryPoint::validReference(trim($this->recoveryPoint))) {
            $problems[] = PackageText::message('migration_recovery_point_required');
        }
        if ($this->migrationDirectory($manifest) === null) {
            $problems[] = PackageText::message('migration_driver_dir_missing', ['driver' => $this->driverKey()]);
        }

        return array_values(array_unique($problems));
    }

    public function apply(PluginPackageManifest $manifest, string $payloadRoot, ?string $expectedTarget = null): void
    {
        $decl = $manifest->migrations;
        if ($decl === null) {
            return;
        }
        $problems = $this->preflight($manifest);
        if ($problems !== []) {
            throw new \RuntimeException($problems[0]);
        }
        $directory = $this->migrationDirectory($manifest);
        if ($directory === null) {
            throw new \RuntimeException(PackageText::message('migration_driver_dir_missing', ['driver' => $this->driverKey()]));
        }
        if ($this->targetResolver === null) {
            throw new \RuntimeException(PackageText::message('migration_target_unregistered'));
        }
        $migrationDir = $payloadRoot . '/' . $directory;
        $dialect = $this->dialect();
        try {
            $catalog = MigrationCatalog::load([$decl->namespace => $migrationDir]);
            $schema = MigrationSchema::fromFile($migrationDir . '/schema-contract.json', $dialect);
            $target = ($this->targetResolver)($decl->namespace, $migrationDir);
        } catch (\Throwable $error) {
            // 装载在迁移意图写入之前失败：库确定没动过，按零写证据上报，
            // 包层据此回滚文件与账本结案，而不是把现场留成未结案迁移
            throw new \Sandadmin\Infra\Migration\Exception\MigrationNotStartedException(PackageText::message('migration_not_started', ['message' => $error->getMessage()]), 0, $error);
        }
        $ownedObjects = null;
        $indexTableResolver = $this->postgresIndexTableResolver();
        $validator = function (string $sql, MigrationFile $file, string $direction) use ($manifest, $decl, $schema, &$ownedObjects, $indexTableResolver): void {
            if ($file->namespace !== $decl->namespace) {
                throw new \RuntimeException(PackageText::message('migration_namespace_mismatch'));
            }
            $ownedObjects ??= $schema->ownedObjectKeys($file->namespace);
            PackageMigrationSql::assertAllowed(
                $sql,
                $manifest->app,
                $this->driverKey(),
                $ownedObjects,
                $indexTableResolver,
            );
        };
        MigrationRunner::forTarget(
            $this->connection,
            $target,
            $catalog,
            new ManualRecoveryPoint(trim($this->recoveryPoint)),
            $this->actor,
            $schema,
            statementValidator: $validator,
        )->upgrade(expectedTarget: $expectedTarget);
    }

    public function ledgerState(string $namespace, ?\Closure $inspect = null): array
    {
        return (new MigrationRunner(
            $this->connection,
            new MigrationCatalog(),
            new ManualRecoveryPoint(trim($this->recoveryPoint)),
            $this->actor,
        ))->ledgerState($namespace, $inspect);
    }

    /**
     * PostgreSQL catalog 同步探针。migration session 固定 search_path 后，
     * current_schema 与结构清单登记的 public schema 一致；查不到索引或查询失败都按失败处理，
     * 绝不回退到只信包内自报名称。
     */
    private function postgresIndexTableResolver(): ?\Closure
    {
        if ($this->dialect() !== MigrationDialect::Postgres) {
            return null;
        }

        return function (string $index): ?string {
            $row = $this->connection->fetchAssociative(
                'SELECT t.relname AS table_name'
                . ' FROM pg_index ix'
                . ' JOIN pg_class i ON i.oid = ix.indexrelid'
                . ' JOIN pg_namespace ni ON ni.oid = i.relnamespace'
                . ' JOIN pg_class t ON t.oid = ix.indrelid'
                . ' WHERE ni.nspname = current_schema() AND i.relname = :index',
                ['index' => $index],
            );
            if (!is_array($row) || !is_string($row['table_name'] ?? null)) {
                return null;
            }

            return strtolower($row['table_name']);
        };
    }

    private function migrationDirectory(PluginPackageManifest $manifest): ?string
    {
        $decl = $manifest->migrations;
        if ($decl === null) {
            return null;
        }

        return $decl->directories[$this->driverKey()] ?? null;
    }

    private function driverKey(): string
    {
        return $this->dialect() === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->connection);
    }
}
