<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationDownDeniedException;
use Sandadmin\Infra\Migration\Exception\MigrationException;

/**
 * 生产 down 门禁：先在建连前验证规范化 APP_ENV=test，再在建连后、取锁和写入前
 * 核对固定 root 白名单。单元测试只能注入内存白名单；生产 CLI 不提供注入入口。
 */
final class MigrationDownPolicy
{
    private const WHITELIST_PATH = '/etc/sandadmin/migration-test-targets.json';

    /** @param list<array<string, mixed>>|null $memoryTargets */
    private function __construct(
        private readonly ?array $memoryTargets = null,
        private readonly string $whitelistPath = self::WHITELIST_PATH,
    ) {
    }

    public static function production(): self
    {
        return new self();
    }

    /**
     * 测试专用内存白名单。该方法不会被 CLI 调用，避免生产经参数绕过固定文件门禁。
     *
     * @param list<array<string, mixed>> $targets
     */
    public static function forTargets(array $targets): self
    {
        return new self($targets);
    }

    /**
     * 建连前门门禁。两个 APP_ENV 来源同时存在且规范化后不同即拒绝；
     * 唯一许可值是 test，prod/production 与其他值一样拒绝。
     *
     * @param array{getenv?: string|false|null, env?: string|null}|null $environment
     */
    public function assertEnvironment(?array $environment = null): void
    {
        $getenvValue = $environment['getenv'] ?? getenv('APP_ENV');
        $envValue = $environment['env'] ?? ($_ENV['APP_ENV'] ?? null);
        $getenvNormalized = is_string($getenvValue) ? self::normalizeEnvironment($getenvValue) : null;
        $envNormalized = is_string($envValue) ? self::normalizeEnvironment($envValue) : null;
        if ($getenvNormalized !== null && $envNormalized !== null && $getenvNormalized !== $envNormalized) {
            throw new MigrationDownDeniedException();
        }
        $normalized = $getenvNormalized ?? $envNormalized;
        if ($normalized !== 'test') {
            throw new MigrationDownDeniedException();
        }
    }


    private static function isPermissionDenied(\Throwable $error): bool
    {
        for ($current = $error; $current instanceof \Throwable; $current = $current->getPrevious()) {
            if ($current->getCode() === '42501' || str_contains($current->getMessage(), 'permission denied')) {
                return true;
            }
        }

        return false;
    }

    private static function mysqlSwitchOff(mixed $value): bool
    {
        return $value === 0 || $value === '0' || $value === false
            || $value === 'OFF' || $value === 'off';
    }

    public static function normalizeEnvironment(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * 建连后、取锁及任何写入前的目标白名单核对。返回实际目标身份供调用方绑定哈希。
     *
     * @return array{dialect: string, server_id: string, database: string, schema: string, database_oid: int|string|null, role: string}
     */
    public function assertTarget(Connection $conn, MigrationDialect $dialect): array
    {
        try {
            $actual = self::probeTarget($conn, $dialect);
        } catch (\Throwable $error) {
            throw new MigrationDownDeniedException($error);
        }
        $targets = $this->memoryTargets ?? $this->readWhitelistTargets();
        $matches = [];
        foreach ($targets as $target) {
            if (($target['purpose'] ?? null) !== 'isolated_migration_test') {
                continue;
            }
            if (($target['dialect'] ?? null) !== $actual['dialect']
                || ($target['server_id'] ?? null) !== $actual['server_id']
                || ($target['database'] ?? null) !== $actual['database']
                || ($target['schema'] ?? null) !== $actual['schema']
                || ($target['role'] ?? null) !== $actual['role']) {
                continue;
            }
            $expectedOid = $target['database_oid'] ?? null;
            if ($expectedOid !== $actual['database_oid']) {
                continue;
            }
            $matches[] = $target;
        }
        if (count($matches) !== 1) {
            throw new MigrationDownDeniedException();
        }

        return $actual;
    }

    /**
     * 读取服务器与目标身份。该探测也是迁移计划 target_hash 的输入，
     * 任何一项无法可靠取得都必须视为不可写目标。
     *
     * @return array{dialect: string, server_id: string, database: string, schema: string, database_oid: int|string|null, role: string}
     */
    public static function probeTarget(Connection $conn, MigrationDialect $dialect): array
    {
        if ($dialect === MigrationDialect::Postgres) {
            $identity = $conn->fetchAssociative(
                'SELECT current_database() AS database, current_schema() AS schema,'
                . ' session_user AS session_user, current_user AS current_user,'
                . ' pg_is_in_recovery() AS in_recovery,'
                . " current_setting('transaction_read_only') AS transaction_read_only"
            );
            if (!is_array($identity)) {
                throw new MigrationException('无法读取 PostgreSQL 会话身份');
            }
            try {
                $system = $conn->fetchAssociative('SELECT system_identifier FROM pg_control_system()');
            } catch (\Throwable $error) {
                if (!self::isPermissionDenied($error)) {
                    throw $error;
                }
                throw new MigrationException(
                    '无法读取 PostgreSQL system_identifier：加固部署可能已收回 pg_control_system() 的 PUBLIC 执行权限；'
                    . '请按部署文档给迁移角色授予窄权限，例如 GRANT EXECUTE ON FUNCTION pg_control_system() TO <migration_role>',
                    0,
                    $error,
                );
            }
            $databaseOid = $conn->fetchOne('SELECT oid FROM pg_database WHERE datname = current_database()');
            $serverId = is_array($system) ? ($system['system_identifier'] ?? null) : null;
            $database = $identity['database'] ?? null;
            $schema = $identity['schema'] ?? null;
            $sessionUser = $identity['session_user'] ?? null;
            $currentUser = $identity['current_user'] ?? null;
            $inRecovery = $identity['in_recovery'] ?? null;
            $transactionReadOnly = $identity['transaction_read_only'] ?? null;
            if ((!is_string($serverId) && !is_int($serverId)) || (string) $serverId === ''
                || !is_string($database) || $database === ''
                || !is_string($schema) || $schema === ''
                || !is_string($sessionUser) || $sessionUser === ''
                || $sessionUser !== $currentUser
                || !in_array($inRecovery, [false, 'f', 0, '0'], true)
                || !in_array($transactionReadOnly, ['off', 'false', '0', false], true)
                || (!is_int($databaseOid) && !(is_string($databaseOid) && ctype_digit($databaseOid)))) {
                throw new MigrationException('无法确认 PostgreSQL 物理迁移目标');
            }

            return [
                'dialect' => 'postgres',
                'server_id' => (string) $serverId,
                'database' => $database,
                'schema' => $schema,
                'database_oid' => (int) $databaseOid,
                'role' => $sessionUser,
            ];
        }

        $identity = $conn->fetchAssociative(
            'SELECT DATABASE() AS database_name, CURRENT_USER() AS role, @@server_uuid AS server_id,'
            . ' @@read_only AS read_only, @@super_read_only AS super_read_only'
        );
        if (!is_array($identity)) {
            throw new MigrationException('无法读取 MySQL 会话身份');
        }
        $database = $identity['database_name'] ?? null;
        $role = $identity['role'] ?? null;
        $serverId = $identity['server_id'] ?? null;
        $readOnly = $identity['read_only'] ?? null;
        $superReadOnly = $identity['super_read_only'] ?? null;
        if (!is_string($database) || $database === ''
            || !is_string($role) || $role === ''
            || !is_string($serverId) || $serverId === ''
            || !self::mysqlSwitchOff($readOnly)
            || !self::mysqlSwitchOff($superReadOnly)) {
            throw new MigrationException('无法确认 MySQL 物理迁移目标');
        }

        return [
            'dialect' => 'mysql',
            'server_id' => $serverId,
            'database' => $database,
            'schema' => $database,
            'database_oid' => null,
            'role' => $role,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function readWhitelistTargets(): array
    {
        $path = $this->whitelistPath;
        if (!is_file($path) || is_link($path)) {
            throw new MigrationDownDeniedException();
        }
        $owner = fileowner($path);
        $permissions = fileperms($path);
        if ($owner !== 0 || $permissions === false || ($permissions & 022) !== 0) {
            throw new MigrationDownDeniedException();
        }
        $parent = dirname($path);
        while (true) {
            $parentPermissions = fileperms($parent);
            if ($parentPermissions === false || ($parentPermissions & 022) !== 0) {
                throw new MigrationDownDeniedException();
            }
            $next = dirname($parent);
            if ($next === $parent) {
                break;
            }
            $parent = $next;
        }
        $json = file_get_contents($path);
        if ($json === false) {
            throw new MigrationDownDeniedException();
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)
            || ($decoded['version'] ?? null) !== 1
            || !isset($decoded['targets'])
            || !is_array($decoded['targets'])) {
            throw new MigrationDownDeniedException();
        }
        $targets = [];
        foreach ($decoded['targets'] as $target) {
            if (!is_array($target)) {
                throw new MigrationDownDeniedException();
            }
            $normalized = [];
            foreach ($target as $key => $value) {
                if (!is_string($key)) {
                    throw new MigrationDownDeniedException();
                }
                $normalized[$key] = $value;
            }
            $targets[] = $normalized;
        }

        return $targets;
    }
}
