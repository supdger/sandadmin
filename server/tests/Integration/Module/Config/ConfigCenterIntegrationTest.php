<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Config;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Config\CryptoConfigCipher;
use Sandadmin\Infra\Config\DbalConfigStore;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Id\LeasedSnowflakeIssuer;
use Sandadmin\Module\Config\ConfigCenter;
use Sandadmin\Module\Config\ConfigHotReload;
use Sandadmin\Module\Config\ConfigRule;
use Sandadmin\Module\Config\ConfigType;
use Sandadmin\Module\Config\MemoryConfigCache;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

final class ConfigCenterIntegrationTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('配置中心集成测试必须提供 SAND_TEST_DB_URL');
        }
        $this->connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        IntegrationSnowflakeFactory::ensureRuntime();
        $this->connection->executeStatement('DELETE FROM sand_system_config_event');
        $this->connection->executeStatement('DELETE FROM sand_system_config_value');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    public function testCenterStoreCacheAndHotReloadWorkTogether(): void
    {
        $store = new DbalConfigStore($this->connection, new LeasedSnowflakeIssuer());
        $key = 'v1=' . base64_encode(str_repeat('k', 32));
        $cipher = new CryptoConfigCipher(new Crypto(EnvKeyProvider::fromSpec($key, '')));
        $center = new ConfigCenter([
            new ConfigRule('rate.limit', ConfigType::Integer, true, 10),
            new ConfigRule('mail.password', ConfigType::Secret, false, null, true, false),
        ], $store, $cipher);
        $cache = new MemoryConfigCache();
        $reload = new ConfigHotReload($center, $cache, 1);
        $reload->watch('rate.limit', 'org-a');

        $center->put('rate.limit', 20, 'org-a');
        $center->put('mail.password', 'secret', 'org-a');
        self::assertTrue($reload->refresh());
        self::assertSame(20, $cache->read($center, 'rate.limit', 'org-a'));
        self::assertSame('[已脱敏]', $center->display('mail.password', 'org-a'));

        $stored = $this->connection->fetchOne(
            "SELECT value_text FROM sand_system_config_value WHERE owner_key = 'org-a' AND config_key = 'mail.password'",
        );
        self::assertIsString($stored);
        self::assertStringNotContainsString('secret', $stored);

        $reload->clearMemory();
        self::assertCount(0, $cache);
    }
}
