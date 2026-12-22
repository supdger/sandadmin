<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use PHPUnit\Framework\Assert;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdActivation;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\LegacyIdTarget;
use Sandadmin\Infra\Id\LegacyIdWatermark;
use Sandadmin\Infra\Id\SnowflakeGenerator;

final class LegacyIdFixture
{
    private const ENV_NAMES = [
        'DB_LEGACY_SNOWFLAKE_MODE',
        'DB_LEGACY_SNOWFLAKE_FLOOR',
        'DB_LEGACY_SNOWFLAKE_EVIDENCE',
        'DB_LEGACY_SNOWFLAKE_TABLES',
        'DB_LEGACY_SNOWFLAKE_TASK_RUN',
        'DB_LEGACY_SNOWFLAKE_DRAIN_FILE',
    ];

    /** @return array<string, string|false> */
    public static function enableLeased(?\PDO $pdo = null, string $floor = '1'): array
    {
        $backup = self::backupEnv();
        if (!$pdo instanceof \PDO) {
            $url = getenv('SAND_TEST_DB_URL');
            Assert::assertIsString($url, '集成编号验收必须提供 SAND_TEST_DB_URL 或显式 PDO');
            $config = DatabaseConfig::normalize(['url' => $url]);
            $pdo = new \PDO(DatabaseConfig::buildPdoDsn($config), $config['user'], $config['password']);
        }
        $dialect = SqlDialect::fromPdo($pdo);
        $clear = $pdo->prepare('DELETE FROM sand_system_setting WHERE ' . $dialect->identifier('key') . ' = :key');
        Assert::assertInstanceOf(\PDOStatement::class, $clear);
        $clear->execute(['key' => LegacyIdActivation::SETTING_KEY]);
        $target = LegacyIdTarget::digestPdo($pdo);
        $writers = LegacyIdPolicy::writerInventoryDigest();
        $release = LegacyIdPolicy::releaseVersion();
        $actualWatermarks = LegacyIdWatermark::readPdo($pdo);
        $highestFloor = (int) $floor;
        foreach ($actualWatermarks as $watermark) {
            $highestFloor = max($highestFloor, (int) $watermark['max_id'], (int) $watermark['next_value']);
        }
        $floor = (string) $highestFloor;
        $drainFile = tempnam(sys_get_temp_dir(), 'legacy-drain-it-');
        Assert::assertIsString($drainFile);
        $tables = [];
        $strategyRaw = file_get_contents(dirname(__DIR__, 3) . '/database/id-strategy.json');
        $strategy = is_string($strategyRaw) ? json_decode($strategyRaw, true) : null;
        Assert::assertIsArray($strategy);
        $strategyTables = $strategy['tables'] ?? null;
        Assert::assertIsArray($strategyTables);
        foreach ([
            LegacyIdPolicy::TABLE_FILE,
            LegacyIdPolicy::TABLE_SESSION,
            LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST,
            LegacyIdPolicy::TABLE_AUDIT_LOG,
            LegacyIdPolicy::TABLE_IDEMPOTENCY_KEY,
            LegacyIdPolicy::TABLE_TASK_RUN,
        ] as $table) {
            $tableStrategy = $strategyTables[$table] ?? null;
            Assert::assertIsArray($tableStrategy);
            $writersForTable = $tableStrategy['writers'] ?? null;
            Assert::assertIsArray($writersForTable);
            $writerCount = count($writersForTable);
            $tables[$table] = [
                'max_id' => $actualWatermarks[$table]['max_id'],
                'next_value' => $actualWatermarks[$table]['next_value'],
                'writer_count' => $writerCount,
            ];
        }
        file_put_contents($drainFile, json_encode([
            'version' => 2,
            'target' => $target,
            'release' => $release,
            'floor' => $floor,
            'writers' => $writers,
            'recovery' => 'integration-recovery-001',
            'approval' => 'integration-approval-001',
            'observed_epoch_seconds' => 1_780_000_000,
            'drained_epoch_seconds' => 1_780_000_001,
            'writer_shutdown' => [
                'reference' => 'integration-writer-shutdown-001',
                'writers' => $writers,
                'stopped_epoch_seconds' => 1_780_000_001,
            ],
            'tables' => $tables,
        ], JSON_UNESCAPED_SLASHES));
        $drain = 'sha256:' . hash('sha256', (string) file_get_contents($drainFile));
        $evidence = implode(';', [
            'target=' . $target,
            'release=' . $release,
            'floor=' . $floor,
            'writers=' . $writers,
            'drain=' . $drain,
            'recovery=integration-recovery-001',
            'approval=integration-approval-001',
        ]);
        putenv('DB_LEGACY_SNOWFLAKE_MODE=leased');
        putenv('DB_LEGACY_SNOWFLAKE_FLOOR=' . $floor);
        putenv('DB_LEGACY_SNOWFLAKE_EVIDENCE=' . $evidence);
        putenv('DB_LEGACY_SNOWFLAKE_TABLES');
        putenv('DB_LEGACY_SNOWFLAKE_TASK_RUN');
        putenv('DB_LEGACY_SNOWFLAKE_DRAIN_FILE=' . $drainFile);
        LegacyIdPolicy::resetForTests();
        IntegrationSnowflakeFactory::ensureRuntime();
        LegacyIdPolicy::mountPdo($pdo);
        $backup['__drain_file'] = $drainFile;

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
        $drainFile = $backup['__drain_file'] ?? false;
        if (is_string($drainFile) && is_file($drainFile)) {
            unlink($drainFile);
        }
        LegacyIdPolicy::resetForTests();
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
    public static function backupEnv(): array
    {
        $backup = [];
        foreach (self::ENV_NAMES as $name) {
            $backup[$name] = getenv($name);
        }

        return $backup;
    }
}
