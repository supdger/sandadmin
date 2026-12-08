<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Dictionary;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Dictionary\DictEntry;
use Sandadmin\Module\Dictionary\DictKind;
use Sandadmin\Module\Dictionary\DictionaryException;
use Sandadmin\Module\Dictionary\DictionaryService;
use Sandadmin\Module\Dictionary\MemoryDictionaryStore;

final class DictionaryServiceTest extends TestCase
{
    public function testEnumAcceptsOnlyRegisteredEnabledValues(): void
    {
        $service = self::service();
        $service->createType('notice_level', '通知级别', DictKind::Enum);
        $service->createEntry('notice_level', new DictEntry('normal', '普通'));
        $service->createEntry('notice_level', new DictEntry('important', '重要'));

        $service->assertValue('notice_level', 'normal');
        self::assertSame(['important', 'normal'], $service->values('notice_level'));

        $this->expectException(DictionaryException::class);
        $service->assertValue('notice_level', 'urgent');
    }

    public function testTreeBuildsNestedNodesInOrder(): void
    {
        $service = self::service();
        $service->createType('region', '地区', DictKind::Tree);
        $service->createEntry('region', new DictEntry('china', '中国', null, true, 1));
        $service->createEntry('region', new DictEntry('shandong', '山东', 'china', true, 2));
        $service->createEntry('region', new DictEntry('qingdao', '青岛', 'shandong', true, 1));
        $service->createEntry('region', new DictEntry('beijing', '北京', 'china', true, 1));

        $tree = $service->tree('region');
        self::assertSame('china', $tree[0]->value);
        self::assertSame('beijing', $tree[0]->children[0]->value);
        self::assertSame('shandong', $tree[0]->children[1]->value);
        self::assertSame('qingdao', $tree[0]->children[1]->children[0]->value);
    }

    public function testTreeRejectsMissingParentAndCycle(): void
    {
        $service = self::service();
        $service->createType('region', '地区', DictKind::Tree);

        try {
            $service->createEntry('region', new DictEntry('child', '子级', 'missing'));
            self::fail('树形字典接受了不存在的父级');
        } catch (DictionaryException) {
        }

        $service->createEntry('region', new DictEntry('a', '甲'));
        try {
            $service->createEntry('region', new DictEntry('b', '乙', 'b'));
            self::fail('树形字典接受了自循环');
        } catch (DictionaryException) {
        }
        $this->addToAssertionCount(1);
    }

    public function testEnumRejectsParent(): void
    {
        $service = self::service();
        $service->createType('notice_level', '通知级别', DictKind::Enum);
        $service->createEntry('notice_level', new DictEntry('normal', '普通'));

        $this->expectException(DictionaryException::class);
        $service->createEntry('notice_level', new DictEntry('child', '子级', 'normal'));
    }

    public function testDisabledAncestorDisablesDescendantValues(): void
    {
        $service = self::service();
        $service->createType('region', '地区', DictKind::Tree);
        $service->createEntry('region', new DictEntry('china', '中国', null, false));
        $service->createEntry('region', new DictEntry('qingdao', '青岛', 'china', true));

        self::assertSame([], $service->values('region'));
        $this->expectException(DictionaryException::class);
        $service->assertValue('region', 'qingdao');
    }

    public function testNumericTextValuesSortAsText(): void
    {
        $service = self::service();
        $service->createType('numeric_level', '数字级别', DictKind::Enum);
        $service->createEntry('numeric_level', new DictEntry('2', '二'));
        $service->createEntry('numeric_level', new DictEntry('10', '十'));

        self::assertSame(['10', '2'], $service->values('numeric_level'));
    }

    public function testDuplicateValueRejected(): void
    {
        $service = self::service();
        $service->createType('notice_level', '通知级别', DictKind::Enum);
        $service->createEntry('notice_level', new DictEntry('normal', '普通'));

        $this->expectException(DictionaryException::class);
        $service->createEntry('notice_level', new DictEntry('normal', '重复'));
    }

    public function testStaleDictionarySnapshotCannotEraseNewEntries(): void
    {
        $store = new MemoryDictionaryStore();
        $service = new DictionaryService($store);
        $service->createType('notice_level', '通知级别', DictKind::Enum);
        $stale = $store->find('notice_level');
        self::assertNotNull($stale);
        $service->createEntry('notice_level', new DictEntry('normal', '普通'));

        try {
            $store->save($stale->withEntry(new DictEntry('important', '重要')));
            self::fail('过期字典快照覆盖了新选项');
        } catch (DictionaryException) {
        }

        self::assertSame(['normal'], $service->values('notice_level'));
    }

    public function testTypeCanBeRenamedWithoutLosingEntries(): void
    {
        $service = self::service();
        $service->createType('notice_level', '通知级别', DictKind::Enum);
        $service->createEntry('notice_level', new DictEntry('normal', '普通'));

        $type = $service->putType('notice_level', '消息级别', DictKind::Enum);

        self::assertSame('消息级别', $type->name);
        $service->assertValue('notice_level', 'normal');
    }

    private static function service(): DictionaryService
    {
        return new DictionaryService(new MemoryDictionaryStore());
    }
}
