<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\service\CaseStore;
use plugin\lvxu\tests\LvxuTestKit;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;

/**
 * 双库冒烟：SAND_TEST_DB_URL 指向隔离 PostgreSQL 或 MySQL 时，按对应方言真实执行
 * 插件迁移「升级→回退→再升级」，再跑案件 CRUD 与期限查询。CI 两套库各跑一遍。
 */
final class CaseStoreDbTest extends TestCase
{
    private ?Connection $connection = null;

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS sand_lvxu_case');
            $this->connection->close();
            $this->connection = null;
        }
    }

    public function testMigrationAndCaseStoreOnTargetDatabase(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向隔离 PostgreSQL 或 MySQL');
        }
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->connection = $connection;
        $this->connection->executeStatement('DROP TABLE IF EXISTS sand_lvxu_case');
        $migrationDir = dirname(__DIR__, 2) . '/migrations' . ($isMysql ? '/mysql' : '');

        $this->runMigrationFile($migrationDir . '/0001_create_lvxu_case.sql');
        $this->runMigrationFile($migrationDir . '/0002_add_lvxu_case_deadline_index.sql');
        $this->runMigrationFile($migrationDir . '/0002_add_lvxu_case_deadline_index.down.sql');
        $this->runMigrationFile($migrationDir . '/0001_create_lvxu_case.down.sql');
        $this->runMigrationFile($migrationDir . '/0001_create_lvxu_case.sql');
        $this->runMigrationFile($migrationDir . '/0002_add_lvxu_case_deadline_index.sql');

        $store = new CaseStore($connection, new SequenceIdSource($isMysql ? 31 : 32), new FixedClock('2026-12-19 08:00:00'));
        $created = $store->create(1, 7, [
            'docket_no' => 'DUAL-1',
            'title' => '双库兼容案件',
            'party_name' => '张三',
            'cause' => '合同纠纷',
            'stage' => 'evidence',
            'evidence_due_date' => '2026-12-25',
            'owner_name' => '李律师',
            'note' => '双库集成测试案件。',
        ]);
        self::assertSame('DUAL-1', $created['docket_no']);
        self::assertSame(1, $store->search(1, ['keyword' => '双库'])['total']);
        self::assertCount(1, $store->upcoming(1, 30, 'DUAL-1'));
        self::assertSame('archived', $store->archive(1, 7, LvxuTestKit::stringValue($created, 'id'), ['version' => 1])['state']);
    }

    private function runMigrationFile(string $file): void
    {
        self::assertFileExists($file);
        $sql = file_get_contents($file);
        self::assertIsString($sql);
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $this->connection?->executeStatement($statement);
            }
        }
    }
}
