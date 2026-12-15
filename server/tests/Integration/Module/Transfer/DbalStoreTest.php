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
use Sandadmin\Infra\Id\LeasedSnowflakeIssuer;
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
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/** 0017 迁移结构的真双库适配器验证；测试库必须由统一迁移执行器铺开。 */
final class DbalStoreTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::connect();
        IntegrationSnowflakeFactory::ensureRuntime();
        foreach (['sand_system_config_event', 'sand_system_config_value', 'sand_system_import_claim', 'sand_system_export_task'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }
        $this->connection->executeStatement("DELETE FROM sand_system_dict_type WHERE code LIKE 'ct\_%'");
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    public function testConfigStoreLayersSecretsAndRevisions(): void
    {
        $store = new DbalConfigStore($this->connection, new LeasedSnowflakeIssuer());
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
        $store = new DbalDictionaryStore($this->connection);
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

        $reloaded = new DictionaryService(new DbalDictionaryStore($this->connection));
        $reloaded->assertValue('ct_region', 'qingdao');
        $reloaded->assertValue('ct_region', $wideValue);
        self::assertSame('qingdao', $reloaded->tree('ct_region')[0]->children[0]->value);

        $this->expectException(DictionaryException::class);
        $reloaded->assertValue('ct_region', 'missing');
    }

    public function testDedupeAndTaskStoresKeepOrgIsolation(): void
    {
        $dedupe = new DbalDedupeStore($this->connection, new LeasedSnowflakeIssuer());
        $hash = hash('sha256', 'same-row');
        self::assertTrue($dedupe->claim('org-a', 'users', $hash));
        self::assertFalse($dedupe->claim('org-a', 'users', $hash));
        self::assertTrue($dedupe->claim('org-b', 'users', $hash));
        self::assertTrue($dedupe->claim('ORG-A', 'users', $hash));
        self::assertTrue($dedupe->claim('org-a', 'roles', $hash));

        $tasks = new DbalTaskStore($this->connection);
        $tasks->add(new ExportTask('900000000000000001', 'org-a', 'users', ExportState::Queued));
        self::assertNotNull($tasks->find('org-a', '900000000000000001'));
        self::assertNull($tasks->find('org-b', '900000000000000001'));
        self::assertCount(1, $tasks->listFor('org-a'));
    }

    public function testConcurrentDedupeClaimsHaveExactlyOneWinnerPerKey(): void
    {
        self::assertTrue(function_exists('pcntl_fork'), '并发幂等测试需要 pcntl');
        self::assertTrue(function_exists('pcntl_waitpid'), '并发幂等测试需要 pcntl');
        $rounds = 24;
        $url = self::databaseUrl();
        $childFile = tempnam(sys_get_temp_dir(), 'sand-claim-child-');
        self::assertIsString($childFile);
        $this->connection->close();

        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
            $count = self::claimRounds($connection, $rounds);
            $connection->close();
            file_put_contents($childFile, (string) $count);
            exit(0);
        }

        $parentConnection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $parentCount = self::claimRounds($parentConnection, $rounds);
        $parentConnection->close();
        $status = 0;
        pcntl_waitpid($pid, $status);
        $childCount = is_file($childFile) ? file_get_contents($childFile) : false;
        unlink($childFile);
        $this->connection = self::connect();

        self::assertIsInt($status);
        self::assertSame(0, pcntl_wexitstatus($status));
        self::assertIsString($childCount);
        self::assertSame($rounds, $parentCount + (int) $childCount);
    }

    public function testExportTaskStateConstraintRejectsIllegalState(): void
    {
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->connection->executeStatement(
            "INSERT INTO sand_system_export_task (id, org_key, kind, state) VALUES (900000000000000009, 'org-a', 'users', 'bad-state')",
        );
    }

    /** @return int 成功认领次数 */
    private static function claimRounds(Connection $connection, int $rounds): int
    {
        IntegrationSnowflakeFactory::ensureRuntime();
        $store = new DbalDedupeStore($connection, new LeasedSnowflakeIssuer());
        $count = 0;
        for ($index = 0; $index < $rounds; $index++) {
            $hash = hash('sha256', 'race-row-' . $index);
            if ($store->claim('org-race', 'users', $hash)) {
                $count++;
            }
        }

        return $count;
    }

    private static function connect(): Connection
    {
        return DriverManager::getConnection(DatabaseUrlParser::parse(self::databaseUrl()));
    }

    private static function databaseUrl(): string
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('DBAL 集成测试必须提供 SAND_TEST_DB_URL');
        }

        return $url;
    }
}
