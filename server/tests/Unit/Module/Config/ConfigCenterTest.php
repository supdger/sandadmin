<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Config;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Config\CryptoConfigCipher;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Config\ConfigCenter;
use Sandadmin\Module\Config\ConfigException;
use Sandadmin\Module\Config\ConfigHotReload;
use Sandadmin\Module\Config\ConfigRule;
use Sandadmin\Module\Config\ConfigScope;
use Sandadmin\Module\Config\ConfigType;
use Sandadmin\Module\Config\MemoryConfigCache;
use Sandadmin\Module\Config\MemoryConfigStore;

final class ConfigCenterTest extends TestCase
{
    public function testOrgOverrideWinsThenFallsBackToPlatform(): void
    {
        [$center, $store] = self::center();
        $center->put('rate.limit', 20);
        $center->put('rate.limit', 30, 'org-a');

        self::assertSame(30, $center->get('rate.limit', 'org-a'));
        self::assertSame(20, $center->get('rate.limit', 'org-b'));
        self::assertSame(20, $center->get('rate.limit'));

        $center->remove('rate.limit', 'org-a');
        self::assertSame(20, $center->get('rate.limit', 'org-a'));
        self::assertSame(2, $store->revision(ConfigScope::org('org-a')));
    }

    public function testSecretStoredEncryptedAndDisplayMasked(): void
    {
        [$center, $store] = self::center();
        $center->put('mail.password', 'plain-secret', 'org-a');

        $stored = $store->read(ConfigScope::org('org-a'), 'mail.password');
        self::assertIsString($stored);
        self::assertStringNotContainsString('plain-secret', $stored);
        self::assertSame('plain-secret', $center->get('mail.password', 'org-a'));
        self::assertSame('[已脱敏]', $center->display('mail.password', 'org-a'));
    }

    public function testTypedRulesRejectInvalidValues(): void
    {
        [$center] = self::center();

        foreach ([true, '20', 20.5, ['x']] as $bad) {
            try {
                $center->put('rate.limit', $bad);
                self::fail('整数配置接受了非法值');
            } catch (ConfigException) {
            }
        }
        try {
            $center->put('rate.limit', 0);
            self::fail('整数配置接受了越界值');
        } catch (ConfigException) {
        }
        $this->addToAssertionCount(1);
    }

    public function testJsonAndDefaultFallbackValidate(): void
    {
        [$center] = self::center();
        self::assertSame(['mode' => 'safe'], $center->get('feature.flags'));

        $center->put('feature.flags', ['mode' => 'fast', 'level' => 2], 'org-a');
        self::assertSame(['mode' => 'fast', 'level' => 2], $center->get('feature.flags', 'org-a'));
    }

    public function testOrgValuesStayIsolated(): void
    {
        [$center] = self::center();
        $center->put('rate.limit', 31, 'org-a');
        $center->put('rate.limit', 32, 'org-b');

        self::assertSame(31, $center->get('rate.limit', 'org-a'));
        self::assertSame(32, $center->get('rate.limit', 'org-b'));
    }

    public function testPlatformOrgKeyDoesNotCollideWithPlatformScope(): void
    {
        [$center] = self::center();
        $center->put('rate.limit', 21);
        $center->put('rate.limit', 31, 'platform');
        $cache = new MemoryConfigCache();

        self::assertSame(21, $cache->read($center, 'rate.limit'));
        self::assertSame(31, $cache->read($center, 'rate.limit', 'platform'));
        self::assertCount(2, $cache);
    }

    public function testOverrideCanBeForbidden(): void
    {
        [$center] = self::center();

        $this->expectException(ConfigException::class);
        $center->put('kernel.node', 9, 'org-a');
    }

    public function testHotReloadUsesVersionAndMemoryClears(): void
    {
        [$center] = self::center();
        $cache = new MemoryConfigCache();
        $reload = new ConfigHotReload($center, $cache, 1);
        $reload->watch('rate.limit', 'org-a');

        self::assertSame(10, $cache->read($center, 'rate.limit', 'org-a'));
        self::assertFalse($reload->refresh());
        $center->put('rate.limit', 33, 'org-a');
        self::assertTrue($reload->refresh());
        self::assertSame(33, $cache->read($center, 'rate.limit', 'org-a'));
        self::assertCount(1, $cache);

        $reload->clearMemory();
        self::assertCount(0, $cache);
    }

    public function testDeletedRequiredHotValueDoesNotBlockRefresh(): void
    {
        [$center] = self::center();
        $center->put('hot.required', 'before');
        $center->put('rate.limit', 20);
        $cache = new MemoryConfigCache();
        $reload = new ConfigHotReload($center, $cache, 1);

        self::assertSame('before', $cache->read($center, 'hot.required'));
        self::assertSame(20, $cache->read($center, 'rate.limit'));
        $center->remove('hot.required');
        $center->put('rate.limit', 33);

        self::assertTrue($reload->refresh());
        self::assertCount(1, $cache);
        self::assertSame(33, $cache->read($center, 'rate.limit'));

        $this->expectException(ConfigException::class);
        $cache->read($center, 'hot.required');
    }

    public function testSecretFallbackAndColdKeyMemoryRules(): void
    {
        try {
            new ConfigRule('bad.secret', ConfigType::Secret, false, 'plain');
            self::fail('敏感配置接受了明文默认值');
        } catch (ConfigException) {
        }
        try {
            new ConfigRule('hot.secret', ConfigType::Secret, false, null, true, true);
            self::fail('敏感配置进入了常驻内存热缓存');
        } catch (ConfigException) {
        }

        [$center] = self::center();
        $cache = new MemoryConfigCache();
        self::assertSame(1, $cache->read($center, 'kernel.node'));
        $center->put('kernel.node', 2);
        self::assertSame(2, $cache->read($center, 'kernel.node'));
        self::assertCount(0, $cache);
    }

    public function testHotReloadRejectsColdKeyWatch(): void
    {
        [$center] = self::center();
        $reload = new ConfigHotReload($center, new MemoryConfigCache(), 1);

        $this->expectException(ConfigException::class);
        $reload->watch('kernel.node');
    }

    public function testIntegerOverflowInStoredValueIsRejected(): void
    {
        [$center, $store] = self::center();
        $store->write(ConfigScope::platform(), 'rate.limit', '999999999999999999999999');

        $this->expectException(ConfigException::class);
        $center->get('rate.limit');
    }

    public function testConfigKeyCannotExceedStoreWidth(): void
    {
        $this->expectException(ConfigException::class);
        new ConfigRule(str_repeat('a', 129), ConfigType::Text);
    }

    /** @return array{ConfigCenter, MemoryConfigStore} */
    private static function center(): array
    {
        $store = new MemoryConfigStore();
        $key = 'v1=' . base64_encode(str_repeat('k', 32));
        $cipher = new CryptoConfigCipher(new Crypto(EnvKeyProvider::fromSpec($key, '')));
        $rules = [
            new ConfigRule('rate.limit', ConfigType::Integer, true, 10, true, true, 1, 100),
            new ConfigRule('hot.required', ConfigType::Text, true, null, true, true),
            new ConfigRule('mail.password', ConfigType::Secret, false, null, true, false),
            new ConfigRule('feature.flags', ConfigType::Json, true, ['mode' => 'safe']),
            new ConfigRule('kernel.node', ConfigType::Integer, true, 1, false, false),
        ];

        return [new ConfigCenter($rules, $store, $cipher), $store];
    }
}
