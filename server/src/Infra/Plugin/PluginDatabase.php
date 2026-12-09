<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Plugin;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\DatabaseUse;
use Sandadmin\Infra\Db\ReplicaReader;
use Sandadmin\Infra\Db\RoutedDatabase;
use Sandadmin\Infra\Db\SelectQuery;
use Sandadmin\Infra\Db\VerifiedDatabaseSubject;

/** 插件 SDK 数据库边界：只暴露参数化查询和事务，不泄露原生 PDO/连接。 */
final readonly class PluginDatabase
{
    public function __construct(
        private PluginConnectionIdentity $identity,
        private RoutedDatabase $database,
    ) {
    }

    /**
     * @param array<string, mixed>|list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = [], bool $consistent = false): array
    {
        $this->assertPluginSql($sql, true);
        $use = $this->beginUse();
        try {
            $select = static fn (ReplicaReader $reader): array => $reader->fetchAll(new SelectQuery($sql, $params));
            return $consistent ? $this->database->consistent($use, $select) : $this->database->read($use, $select);
        } finally {
            $use->close();
        }
    }

    /** @param array<string, mixed>|list<mixed> $params */
    public function fetchOne(string $sql, array $params = [], bool $consistent = true): mixed
    {
        $this->assertPluginSql($sql, true);
        $use = $this->beginUse();
        try {
            $select = static fn (ReplicaReader $reader): mixed => $reader->fetchOne(new SelectQuery($sql, $params));
            return $consistent ? $this->database->consistent($use, $select) : $this->database->read($use, $select);
        } finally {
            $use->close();
        }
    }

    /** @param array<string, mixed>|list<mixed> $params */
    public function execute(string $sql, array $params = []): int
    {
        $this->assertPluginSql($sql, false);
        $use = $this->beginUse();
        try {
            $stickiness = $this->database->stickiness();
            $subject = $use->subject();
            if (!$stickiness instanceof \Sandadmin\Infra\Db\WriteStickiness || !$subject instanceof VerifiedDatabaseSubject) {
                return $this->database->write($use, static function (Connection $connection) use ($sql, $params): int {
                    $affected = $connection->executeStatement($sql, $params);

                    return is_int($affected) ? $affected : 0;
                });
            }
            $token = $stickiness->newToken();
            $result = $this->database->transactional($use, static function (Connection $connection) use ($sql, $params, $stickiness, $subject, $token): int {
                $stickiness->markInTransaction($subject, $token);
                $affected = $connection->executeStatement($sql, $params);

                return is_int($affected) ? $affected : 0;
            });
            try {
                $stickiness->confirm($subject, $token);
            } catch (\Throwable $error) {
                error_log('插件写后读粘滞确认失败：' . $error::class);
            }

            return $result;
        } finally {
            $use->close();
        }
    }

    /**
     * 事务回调只接收受限事务口；原生 DBAL/PDO 连接不进入插件代码。
     *
     * @template T
     * @param callable(PluginTransaction): T $operation
     * @return T
     */
    public function transactional(callable $operation): mixed
    {
        $use = $this->beginUse();
        try {
            $stickiness = $this->database->stickiness();
            $subject = $use->subject();
            if (!$stickiness instanceof \Sandadmin\Infra\Db\WriteStickiness || !$subject instanceof VerifiedDatabaseSubject) {
                return $this->database->transactional(
                    $use,
                    fn (Connection $connection): mixed => \Closure::fromCallable($operation)->__invoke(new PluginTransaction($this->identity, $connection)),
                );
            }
            $token = $stickiness->newToken();
            $identity = $this->identity;
            $result = $this->database->transactional(
                $use,
                static function (Connection $connection) use ($operation, $stickiness, $subject, $token, $identity): mixed {
                    $stickiness->markInTransaction($subject, $token);

                    return \Closure::fromCallable($operation)->__invoke(new PluginTransaction($identity, $connection));
                },
            );
            try {
                $stickiness->confirm($subject, $token);
            } catch (\Throwable $error) {
                error_log('插件写后读粘滞确认失败：' . $error::class);
            }

            return $result;
        } finally {
            $use->close();
        }
    }

    private function beginUse(): DatabaseUse
    {
        $use = DatabaseUse::begin($this->database->definition()->epoch);
        $use->bindSubject(VerifiedDatabaseSubject::forPlugin($this->identity->plugin));

        return $use;
    }

    /** 表边界是 SDK 内部契约；只对同包受限事务口开放。 */
    public static function assertSql(string $sql, bool $read, string $tablePrefix): void
    {
        // 先抹掉字符串字面量与注释，避免用注释/常量伪装表名，也避免正常文案误伤。
        $scrubbed = preg_replace("/'([^']|'')*'/", "''", $sql) ?? $sql;
        $scrubbed = preg_replace('~/\*.*?\*/~s', ' ', $scrubbed) ?? $scrubbed;
        $scrubbed = preg_replace('~--[^\r\n]*~', ' ', $scrubbed) ?? $scrubbed;
        $normalized = strtolower($scrubbed);
        if (str_contains($normalized, ';')) {
            throw new \InvalidArgumentException('插件 SQL 不允许多语句');
        }
        if (preg_match('/(?:^|[^a-z0-9_])sand_system_[a-z0-9_]+/i', $normalized) === 1) {
            throw new \InvalidArgumentException('插件不得直写或直读宿主 sand_system 表');
        }
        if (preg_match_all('/\b(?:from|join|into|update)\s+([a-z][a-z0-9_.]*)/i', $normalized, $matches) < 1) {
            throw new \InvalidArgumentException('插件 SQL 必须显式访问本插件前缀的表');
        }
        $prefix = strtolower($tablePrefix);
        foreach ($matches[1] as $table) {
            $parts = explode('.', $table);
            $tableName = end($parts);
            if (!str_starts_with($tableName, $prefix)) {
                throw new \InvalidArgumentException('插件 SQL 只能访问本插件前缀的表');
            }
        }
        if (!$read && preg_match('/^\s*(insert|update|delete|replace)\b/i', $scrubbed) !== 1) {
            throw new \InvalidArgumentException('插件写入口只接受参数化 DML');
        }
    }

    private function assertPluginSql(string $sql, bool $read): void
    {
        self::assertSql($sql, $read, $this->identity->tablePrefix);
    }
}
