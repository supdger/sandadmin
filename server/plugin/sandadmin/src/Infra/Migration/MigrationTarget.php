<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 单次迁移执行的权威目标绑定（P0-01）：
 * 明确限定一个实际数据库目标、一个迁移命名空间、一套方言结构清单与所有权边界。
 */
final readonly class MigrationTarget
{
    public function __construct(
        public string $connectionName,
        public MigrationDialect $driver,
        public string $databaseIdentity,
        public string $schemaName,
        public string $namespace,
        public string $migrationDirectory,
        public string $schemaContractPath,
        public MigrationOwnershipScope $ownershipScope,
        public ?string $expectedServerId = null,
        public ?string $expectedRole = null,
    ) {
        if (trim($this->connectionName) === '') {
            throw new \InvalidArgumentException('迁移目标缺少 connectionName');
        }
        if (trim($this->databaseIdentity) === '') {
            throw new \InvalidArgumentException('迁移目标缺少 databaseIdentity');
        }
        if (!self::isValidSchemaName($this->schemaName)) {
            throw new \InvalidArgumentException("迁移目标 schemaName 非法：{$this->schemaName}");
        }
        if (preg_match('/^[a-z0-9][a-z0-9\-]*$/', $this->namespace) !== 1) {
            throw new \InvalidArgumentException("迁移目标 namespace 非法：{$this->namespace}");
        }
        if ($this->ownershipScope->namespace !== $this->namespace) {
            throw new \InvalidArgumentException(
                "迁移目标 namespace({$this->namespace}) 与所有权边界({$this->ownershipScope->namespace})不一致"
            );
        }
        if (trim($this->migrationDirectory) === '') {
            throw new \InvalidArgumentException('迁移目标缺少 migrationDirectory');
        }
        if (trim($this->schemaContractPath) === '') {
            throw new \InvalidArgumentException('迁移目标缺少 schemaContractPath');
        }
    }

    public static function forHost(
        string $connectionName,
        MigrationDialect $driver,
        string $databaseIdentity,
        string $migrationDirectory,
        ?string $schemaName = null,
        ?string $schemaContractPath = null,
        ?string $expectedServerId = null,
        ?string $expectedRole = null,
    ): self {
        $resolvedSchema = self::resolveSchema($driver, $databaseIdentity, $schemaName);
        $resolvedContract = $schemaContractPath ?? (rtrim($migrationDirectory, '/') . '/schema-contract.json');

        return new self(
            connectionName: $connectionName,
            driver: $driver,
            databaseIdentity: $databaseIdentity,
            schemaName: $resolvedSchema,
            namespace: 'host',
            migrationDirectory: $migrationDirectory,
            schemaContractPath: $resolvedContract,
            ownershipScope: MigrationOwnershipScope::forHost(),
            expectedServerId: $expectedServerId,
            expectedRole: $expectedRole,
        );
    }

    public static function forPlugin(
        string $connectionName,
        MigrationDialect $driver,
        string $databaseIdentity,
        string $namespace,
        string $migrationDirectory,
        ?string $schemaName = null,
        ?string $schemaContractPath = null,
        ?string $declaredTablePrefix = null,
        ?string $expectedServerId = null,
        ?string $expectedRole = null,
    ): self {
        if (in_array(strtolower($connectionName), ['default', 'dsn', 'host', 'main', 'pgsql', 'mysql'], true)
            || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $connectionName) !== 1) {
            throw new \InvalidArgumentException('插件迁移必须绑定独立登记的插件迁移连接，禁止使用宿主或临时连接');
        }
        $resolvedSchema = self::resolveSchema($driver, $databaseIdentity, $schemaName);
        $resolvedContract = $schemaContractPath ?? (rtrim($migrationDirectory, '/') . '/schema-contract.json');

        return new self(
            connectionName: $connectionName,
            driver: $driver,
            databaseIdentity: $databaseIdentity,
            schemaName: $resolvedSchema,
            namespace: $namespace,
            migrationDirectory: $migrationDirectory,
            schemaContractPath: $resolvedContract,
            ownershipScope: MigrationOwnershipScope::forPlugin($namespace, $declaredTablePrefix),
            expectedServerId: $expectedServerId,
            expectedRole: $expectedRole,
        );
    }


    private static function resolveSchema(MigrationDialect $driver, string $databaseIdentity, ?string $schemaName): string
    {
        if ($schemaName !== null) {
            return $schemaName;
        }
        if ($driver === MigrationDialect::Postgres) {
            return 'public';
        }
        $slash = strrpos($databaseIdentity, '/');
        $database = $slash === false ? $databaseIdentity : substr($databaseIdentity, $slash + 1);

        return $database !== '' ? $database : $databaseIdentity;
    }

    public static function isValidSchemaName(string $schemaName): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_$-]{0,62}$/', $schemaName) === 1;
    }

    public static function isValidPgSchema(string $schemaName): bool
    {
        return preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $schemaName) === 1;
    }
}
