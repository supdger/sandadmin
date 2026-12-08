<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\SystemClock;

/**
 * 一次性 CLI 的雪花节点装配。CLI 不进 webman 固定进程布局，必须从
 * SAND_IDGEN_CLI_NODE_RANGE 独立小号段抢数据库连接级锁；锁随连接释放，
 * 防止并发 CLI 复用同一节点后在同毫秒重序发号。
 */
final class CliSnowflake
{
    private function __construct()
    {
    }

    public static function mountPdo(\PDO $pdo, bool $required = false): void
    {
        $range = getenv('SAND_IDGEN_CLI_NODE_RANGE');
        if (!is_string($range) || trim($range) === '') {
            if ($required) {
                throw new SnowflakeConfigException('leased CLI 必须配置独立 SAND_IDGEN_CLI_NODE_RANGE');
            }

            return;
        }
        [$start, $end] = self::parseRange($range, 'SAND_IDGEN_CLI_NODE_RANGE');
        $backwards = self::readPositiveInt(getenv('SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'), 'SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS');
        $webRange = getenv('SAND_IDGEN_NODE_RANGE');
        if (is_string($webRange) && trim($webRange) !== '') {
            [$webStart, $webEnd] = self::parseRange($webRange, 'SAND_IDGEN_NODE_RANGE');
            if ($start <= $webEnd && $webStart <= $end) {
                throw new SnowflakeConfigException('CLI 雪花节点小号段不得与 webman 号段重叠');
            }
        }
        for ($node = $start; $node <= $end; $node++) {
            if (!self::tryLock($pdo, $node)) {
                continue;
            }
            SnowflakeRuntime::mount(new SnowflakeGenerator($node, new SystemClock(), $backwards));

            return;
        }
        throw new SnowflakeConfigException('CLI 雪花节点小号段已占满，请扩大 SAND_IDGEN_CLI_NODE_RANGE 或稍后重试');
    }

    /** @return array{0:int,1:int} */
    private static function parseRange(string $value, string $name): array
    {
        if (preg_match('/^(\d+)\s*-\s*(\d+)$/', trim($value), $match) !== 1) {
            throw new SnowflakeConfigException($name . ' 格式必须是 "起始-结束"');
        }
        $start = (int) $match[1];
        $end = (int) $match[2];
        if ($start > $end || $end > SnowflakeGenerator::NODE_MAX) {
            throw new SnowflakeConfigException($name . ' 超出合法节点范围');
        }

        return [$start, $end];
    }

    private static function readPositiveInt(mixed $value, string $name): int
    {
        if (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0) {
            return (int) trim($value);
        }
        throw new SnowflakeConfigException($name . ' 必须是正整数毫秒');
    }

    private static function tryLock(\PDO $pdo, int $node): bool
    {
        $dialect = SqlDialect::fromPdo($pdo);
        if ($dialect->isPostgresql()) {
            $namespace = hexdec(substr(hash('sha256', 'sandadmin-cli-snowflake'), 0, 7));
            $statement = $pdo->prepare('SELECT pg_try_advisory_lock(:namespace, :node)');
            if (!$statement instanceof \PDOStatement) {
                throw new SnowflakeConfigException('无法申请 CLI 雪花节点锁');
            }
            $statement->execute(['namespace' => $namespace, 'node' => $node]);
            $locked = $statement->fetchColumn();

            return in_array($locked, [true, 't', 1, '1'], true);
        }

        $statement = $pdo->prepare('SELECT GET_LOCK(:name, 0)');
        if (!$statement instanceof \PDOStatement) {
            throw new SnowflakeConfigException('无法申请 CLI 雪花节点锁');
        }
        $statement->execute(['name' => 'sandadmin-cli-snowflake-' . $node]);
        $value = $statement->fetchColumn();

        return $value === 1 || $value === '1';
    }
}
