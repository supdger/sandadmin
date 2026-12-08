<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Dictionary;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Dictionary\DbalDictionaryStore;
use Sandadmin\Module\Dictionary\DictEntry;
use Sandadmin\Module\Dictionary\DictKind;
use Sandadmin\Module\Dictionary\DictionaryService;

final class DictionaryIntegrationTest extends TestCase
{
    private const TYPE = 'ct_integration_region';

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('字典集成测试必须提供 SAND_TEST_DB_URL');
        }
        $this->connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->connection->executeStatement('DELETE FROM sand_system_dict_type WHERE code = :code', ['code' => self::TYPE]);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DELETE FROM sand_system_dict_type WHERE code = :code', ['code' => self::TYPE]);
            $this->connection->close();
        }
    }

    public function testStoreServiceAndTreeValidationWorkTogether(): void
    {
        $service = new DictionaryService(new DbalDictionaryStore($this->connection));
        $service->createType(self::TYPE, '集成地区', DictKind::Tree);
        $service->createEntry(self::TYPE, new DictEntry('china', '中国'));
        $service->createEntry(self::TYPE, new DictEntry('qingdao', '青岛', 'china'));

        $service->assertValue(self::TYPE, 'qingdao');
        self::assertSame(['china', 'qingdao'], $service->values(self::TYPE));
        self::assertSame('qingdao', $service->tree(self::TYPE)[0]->children[0]->value);
    }
}
