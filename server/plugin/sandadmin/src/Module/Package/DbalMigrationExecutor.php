<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;

/**
 * 用目标数据库连接执行插件迁移。这里只挑选包内对应方言目录并交给统一
 * MigrationRunner；恢复点、迁移锁、意图账本、结构核验全部沿用宿主口径。
 */
final class DbalMigrationExecutor implements PluginMigrationExecutor
{
    private ?MigrationDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $recoveryPoint,
        private readonly string $actor,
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
        $migrationDir = $payloadRoot . '/' . $directory;
        $dialect = $this->dialect();
        $catalog = MigrationCatalog::load([$decl->namespace => $migrationDir]);
        $schema = MigrationSchema::fromFile($migrationDir . '/schema-contract.json', $dialect);
        $this->runner($catalog, $schema)->upgrade(expectedTarget: $expectedTarget);
    }

    public function ledgerState(string $namespace, ?\Closure $inspect = null): array
    {
        return $this->runner(new MigrationCatalog())->ledgerState($namespace, $inspect);
    }

    private function runner(MigrationCatalog $catalog, ?MigrationSchema $schema = null): MigrationRunner
    {
        return new MigrationRunner(
            $this->connection,
            $catalog,
            new ManualRecoveryPoint(trim($this->recoveryPoint)),
            $this->actor,
            $schema,
        );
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
