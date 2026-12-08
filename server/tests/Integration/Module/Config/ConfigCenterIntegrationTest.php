<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Config;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Config\CryptoConfigCipher;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Config\ConfigCenter;
use Sandadmin\Module\Config\ConfigHotReload;
use Sandadmin\Module\Config\ConfigRule;
use Sandadmin\Module\Config\ConfigType;
use Sandadmin\Module\Config\MemoryConfigCache;
use Sandadmin\Module\Config\MemoryConfigStore;

final class ConfigCenterIntegrationTest extends TestCase
{
    public function testCenterStoreCacheAndHotReloadWorkTogether(): void
    {
        $store = new MemoryConfigStore();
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

        $reload->clearMemory();
        self::assertCount(0, $cache);
    }
}
