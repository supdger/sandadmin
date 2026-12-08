<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Dictionary;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Dictionary\DictEntry;
use Sandadmin\Module\Dictionary\DictKind;
use Sandadmin\Module\Dictionary\DictionaryService;
use Sandadmin\Module\Dictionary\MemoryDictionaryStore;

final class DictionaryIntegrationTest extends TestCase
{
    public function testStoreServiceAndTreeValidationWorkTogether(): void
    {
        $service = new DictionaryService(new MemoryDictionaryStore());
        $service->createType('region', '地区', DictKind::Tree);
        $service->createEntry('region', new DictEntry('china', '中国'));
        $service->createEntry('region', new DictEntry('qingdao', '青岛', 'china'));

        $service->assertValue('region', 'qingdao');
        self::assertSame(['china', 'qingdao'], $service->values('region'));
        self::assertSame('qingdao', $service->tree('region')[0]->children[0]->value);
    }
}
