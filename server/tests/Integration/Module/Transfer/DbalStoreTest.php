<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Transfer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Config\CryptoConfigCipher;
use Sandadmin\Infra\Config\DbalConfigStore;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Dictionary\DbalDictionaryStore;
use Sandadmin\Infra\Transfer\DbalDedupeStore;
use Sandadmin\Infra\Transfer\DbalTaskStore;
use Sandadmin\Module\Config\ConfigCenter;
use Sandadmin\Module\Config\ConfigRule;
use Sandadmin\Module\Config\ConfigScope;
use Sandadmin\Module\Config\ConfigType;
use Sandadmin\Module\Dictionary\DictionaryException;
use Sandadmin\Module\Dictionary\DictionaryService;
use Sandadmin\Module\Dictionary\DictEntry;
use Sandadmin\Module\Dictionary\DictKind;
use Sandadmin\Module\Transfer\ExportState;
use Sandadmin\Module\Transfer\ExportTask;

/** 候选表结构的真实双库适配器验证；无 SAND_TEST_DB_URL 时按仓库约定跳过。 */
final class DbalStoreTest extends TestCase
{
    private static ?Connection $connection = null;
    private static bool $mysql = false;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL 测试库');
        }
        self::$connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$mysql = str_starts_with(strtolower($url), 'mysql');
        self::ensureSchema();
    }

    protected function setUp(): void
    {
        $connection = self::connection();
        foreach (['sand_system_config_event', 'sand_system_config_value', 'sand_system_import_claim', 'sand_system_export_task'] as $table) {
            $connection->executeStatement('DELETE FROM ' . $table);
        }
        $connection->executeStatement("DELETE FROM sand_system_dict_type WHERE code LIKE 'ct\_%'");
    }

    public function testConfigStoreLayersSecretsAndRevisions(): void
    {
        $store = new DbalConfigStore(self::connection());
        $key = 'v1=' . base64_encode(str_repeat('k', 32));
        $cipher = new CryptoConfigCipher(new Crypto(EnvKeyProvider::fromSpec($key, '')));
        $center = new ConfigCenter([
            new ConfigRule('rate.limit', ConfigType::Integer, true, 10, true, true, 1, 100),
            new ConfigRule('mail.password', ConfigType::Secret, false, null, true, false),
        ], $store, $cipher);

        $center->put('rate.limit', 20);
        $center->put('rate.limit', 30, 'org-a');
        $center->put('rate.limit', 40, 'ORG-A');
        self::assertSame(30, $center->get('rate.limit', 'org-a'));
        self::assertSame(40, $center->get('rate.limit', 'ORG-A'));
        self::assertSame(20, $center->get('rate.limit', 'org-b'));
        self::assertGreaterThan(0, $store->revision(ConfigScope::org('org-a')));

        $center->put('mail.password', 'db-secret', 'org-a');
        $stored = $store->read(ConfigScope::org('org-a'), 'mail.password');
        self::assertIsString($stored);
        self::assertStringNotContainsString('db-secret', $stored);
        self::assertSame('db-secret', $center->get('mail.password', 'org-a'));
        self::assertSame('[已脱敏]', $center->display('mail.password', 'org-a'));

        $center->remove('rate.limit', 'org-a');
        self::assertSame(20, $center->get('rate.limit', 'org-a'));
    }

    public function testDictionaryStoreReloadsTreeAndRejectsIllegalValue(): void
    {
        $store = new DbalDictionaryStore(self::connection());
        $service = new DictionaryService($store);
        $service->createType('ct_region', '候选区域', DictKind::Tree);
        $stale = $store->find('ct_region');
        self::assertNotNull($stale);
        $service->createEntry('ct_region', new DictEntry('china', '中国', null, true, 1));
        $service->createEntry('ct_region', new DictEntry('qingdao', '青岛', 'china', true, 1));

        try {
            $store->save($stale->withEntry(new DictEntry('lost', '丢失')));
            self::fail('过期字典快照覆盖了新选项');
        } catch (DictionaryException) {
        }

        $wideValue = str_repeat('界', 64);
        $service->createEntry('ct_region', new DictEntry($wideValue, '边界', null, true, 2));

        $reloaded = new DictionaryService(new DbalDictionaryStore(self::connection()));
        $reloaded->assertValue('ct_region', 'qingdao');
        $reloaded->assertValue('ct_region', $wideValue);
        self::assertSame('qingdao', $reloaded->tree('ct_region')[0]->children[0]->value);

        $this->expectException(DictionaryException::class);
        $reloaded->assertValue('ct_region', 'missing');
    }

    public function testDedupeAndTaskStoresKeepOrgIsolation(): void
    {
        $dedupe = new DbalDedupeStore(self::connection());
        $hash = hash('sha256', 'same-row');
        self::assertTrue($dedupe->claim('org-a', 'users', $hash));
        self::assertFalse($dedupe->claim('org-a', 'users', $hash));
        self::assertTrue($dedupe->claim('org-b', 'users', $hash));
        self::assertTrue($dedupe->claim('ORG-A', 'users', $hash));
        self::assertTrue($dedupe->claim('org-a', 'roles', $hash));

        $tasks = new DbalTaskStore(self::connection());
        $tasks->add(new ExportTask('900000000000000001', 'org-a', 'users', ExportState::Queued));
        self::assertNotNull($tasks->find('org-a', '900000000000000001'));
        self::assertNull($tasks->find('org-b', '900000000000000001'));
        self::assertCount(1, $tasks->listFor('org-a'));
    }

    private static function ensureSchema(): void
    {
        $connection = self::connection();
        if (self::$mysql) {
            self::ensureMysqlDictColumn('sand_system_dict_type', 'kind', "ADD COLUMN kind varchar(8) NOT NULL DEFAULT 'enum'");
            self::ensureMysqlDictColumn('sand_system_dict_type', 'revision', 'ADD COLUMN revision bigint NOT NULL DEFAULT 1');
            self::ensureMysqlDictColumn('sand_system_dict_item', 'parent_value', 'ADD COLUMN parent_value varchar(64) NULL');
            $statements = [
                'CREATE TABLE IF NOT EXISTS sand_system_config_value ('
                . 'id bigint unsigned NOT NULL AUTO_INCREMENT, scope varchar(16) NOT NULL, owner_key varchar(64) NOT NULL,'
                . ' config_key varchar(128) NOT NULL, value_text text NOT NULL,'
                . ' create_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' update_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,'
                . ' delete_time datetime(0) NULL, PRIMARY KEY (id),'
                . ' UNIQUE KEY uk_sand_system_config_value_scope (scope, owner_key, config_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
                'CREATE TABLE IF NOT EXISTS sand_system_config_event ('
                . 'id bigint unsigned NOT NULL AUTO_INCREMENT, scope varchar(16) NOT NULL, owner_key varchar(64) NOT NULL,'
                . ' config_key varchar(128) NOT NULL, action varchar(16) NOT NULL,'
                . ' create_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),'
                . ' KEY ix_sand_system_config_event_scope (scope, owner_key, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
                'CREATE TABLE IF NOT EXISTS sand_system_import_claim ('
                . 'id bigint unsigned NOT NULL AUTO_INCREMENT, org_key varchar(64) NOT NULL, kind varchar(64) NOT NULL,'
                . ' claim_hash char(64) NOT NULL, claim_token char(64) NOT NULL,'
                . ' create_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id),'
                . ' UNIQUE KEY uk_sand_system_import_claim_scope (org_key, kind, claim_hash),'
                . ' KEY ix_sand_system_import_claim_org (org_key, kind, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
                'CREATE TABLE IF NOT EXISTS sand_system_export_task ('
                . 'id bigint unsigned NOT NULL, org_key varchar(64) NOT NULL, kind varchar(64) NOT NULL, state varchar(16) NOT NULL,'
                . ' create_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' update_time datetime(0) NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id),'
                . ' KEY ix_sand_system_export_task_org (org_key, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
            ];
        } else {
            $statements = [
                "ALTER TABLE sand_system_dict_type ADD COLUMN IF NOT EXISTS kind varchar(8) NOT NULL DEFAULT 'enum'",
                'ALTER TABLE sand_system_dict_type ADD COLUMN IF NOT EXISTS revision bigint NOT NULL DEFAULT 1',
                'ALTER TABLE sand_system_dict_item ADD COLUMN IF NOT EXISTS parent_value varchar(64) NULL',
                'CREATE TABLE IF NOT EXISTS sand_system_config_value ('
                . 'id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, scope varchar(16) NOT NULL, owner_key varchar(64) NOT NULL,'
                . ' config_key varchar(128) NOT NULL, value_text text NOT NULL,'
                . ' create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' update_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP, delete_time timestamptz(0) NULL,'
                . ' CONSTRAINT uk_sand_system_config_value_scope UNIQUE (scope, owner_key, config_key))',
                'CREATE TABLE IF NOT EXISTS sand_system_config_event ('
                . 'id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, scope varchar(16) NOT NULL, owner_key varchar(64) NOT NULL,'
                . ' config_key varchar(128) NOT NULL, action varchar(16) NOT NULL,'
                . ' create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP)',
                'CREATE INDEX IF NOT EXISTS ix_sand_system_config_event_scope ON sand_system_config_event (scope, owner_key, id)',
                'CREATE TABLE IF NOT EXISTS sand_system_import_claim ('
                . 'id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, org_key varchar(64) NOT NULL, kind varchar(64) NOT NULL,'
                . ' claim_hash char(64) NOT NULL, claim_token char(64) NOT NULL,'
                . ' create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' CONSTRAINT uk_sand_system_import_claim_scope UNIQUE (org_key, kind, claim_hash))',
                'CREATE INDEX IF NOT EXISTS ix_sand_system_import_claim_org ON sand_system_import_claim (org_key, kind, id)',
                'CREATE TABLE IF NOT EXISTS sand_system_export_task ('
                . 'id bigint PRIMARY KEY, org_key varchar(64) NOT NULL, kind varchar(64) NOT NULL, state varchar(16) NOT NULL,'
                . ' create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' update_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP)',
                'CREATE INDEX IF NOT EXISTS ix_sand_system_export_task_org ON sand_system_export_task (org_key, id)',
            ];
        }
        foreach ($statements as $statement) {
            $connection->executeStatement($statement);
        }
    }

    private static function ensureMysqlDictColumn(string $table, string $column, string $alteration): void
    {
        $connection = self::connection();
        $found = $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.columns'
            . ' WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column',
            ['table' => $table, 'column' => $column],
        );
        if (!is_numeric($found) || (int) $found === 0) {
            $connection->executeStatement('ALTER TABLE ' . $table . ' ' . $alteration);
        }
    }

    private static function connection(): Connection
    {
        if (self::$connection === null) {
            throw new \RuntimeException('数据库连接未初始化');
        }

        return self::$connection;
    }
}
