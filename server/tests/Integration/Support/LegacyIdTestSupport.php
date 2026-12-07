<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use PHPUnit\Framework\Assert;
use Sandadmin\Infra\Id\SnowflakeGenerator;

final class LegacyIdTestSupport
{
    private const ENV_NAMES = [
        'DB_LEGACY_SNOWFLAKE_MODE',
        'DB_LEGACY_SNOWFLAKE_FLOOR',
        'DB_LEGACY_SNOWFLAKE_EVIDENCE',
        'DB_LEGACY_SNOWFLAKE_TABLES',
        'DB_LEGACY_SNOWFLAKE_TASK_RUN',
    ];

    /** @return array<string, string|false> */
    public static function enableLeased(): array
    {
        $backup = self::backupEnv();
        putenv('DB_LEGACY_SNOWFLAKE_MODE=leased');
        putenv('DB_LEGACY_SNOWFLAKE_FLOOR=1');
        putenv('DB_LEGACY_SNOWFLAKE_EVIDENCE=target=integration-db;recovery=integration-recovery;approval=integration-approval');
        putenv('DB_LEGACY_SNOWFLAKE_TABLES');
        putenv('DB_LEGACY_SNOWFLAKE_TASK_RUN');

        return $backup;
    }

    /** @param array<string, string|false> $backup */
    public static function restoreEnv(array $backup): void
    {
        foreach (self::ENV_NAMES as $name) {
            $value = $backup[$name] ?? false;
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
    }

    public static function assertSnowflakeId(mixed $value): int
    {
        Assert::assertTrue(is_int($value) || (is_string($value) && ctype_digit($value)), '编号应为十进制 bigint');
        $id = (int) $value;
        $decoded = SnowflakeGenerator::decode($id);
        Assert::assertGreaterThanOrEqual(SnowflakeGenerator::EPOCH_MS, $decoded['ms']);
        Assert::assertGreaterThanOrEqual(0, $decoded['node_id']);
        Assert::assertLessThanOrEqual(SnowflakeGenerator::NODE_MAX, $decoded['node_id']);

        return $id;
    }

    /** @return array<string, string|false> */
    private static function backupEnv(): array
    {
        $backup = [];
        foreach (self::ENV_NAMES as $name) {
            $backup[$name] = getenv($name);
        }

        return $backup;
    }
}
