<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\service\CaseBookService;
use plugin\lvxu\app\service\CaseStore;
use plugin\lvxu\app\service\LvxuException;
use plugin\lvxu\tests\LvxuTestKit;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;

final class CaseStoreTest extends TestCase
{
    public function testCreateSearchUpdateArchiveAndDeadline(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(21), new FixedClock('2026-12-19 08:00:00'));
            $created = $store->create(1, 7, [
                'docket_no' => '（2026）鲁0202民初1001号',
                'title' => '民间借贷纠纷',
                'party_name' => '张三',
                'cause' => '民间借贷纠纷',
                'stage' => 'evidence',
                'evidence_due_date' => '2026-12-25',
                'hearing_date' => '2027-01-05',
                'appeal_due_date' => null,
                'owner_name' => '李律师',
                'note' => '原告主张偿还借款本金及利息。',
            ]);

            self::assertSame('active', $created['state']);
            self::assertSame(1, $created['version']);
            self::assertNotSame('', $created['id']);

            $page = $store->search(1, ['page' => 1, 'page_size' => 10, 'keyword' => '借贷']);
            self::assertSame(1, $page['total']);
            $pageItems = LvxuTestKit::arrayListValue($page, 'items');
            self::assertSame('（2026）鲁0202民初1001号', LvxuTestKit::stringValue($pageItems[0], 'docket_no'));
            self::assertSame([], $store->search(2, ['page' => 1, 'page_size' => 10])['items'], '其他组织不能读取案件');

            $updated = $store->update(1, 8, LvxuTestKit::stringValue($created, 'id'), ['stage' => 'hearing', 'appeal_due_date' => '2027-01-20', 'version' => 1]);
            self::assertSame('hearing', $updated['stage']);
            self::assertSame(2, $updated['version']);
            self::assertSame('8', $updated['updated_by']);

            $deadlines = $store->upcoming(1, 40);
            self::assertCount(3, $deadlines);
            self::assertSame('evidence', $deadlines[0]['deadline_type']);
            self::assertSame('2026-12-25', $deadlines[0]['due_date']);
            self::assertSame(6, $deadlines[0]['days_left']);
            self::assertSame('hearing', $deadlines[1]['deadline_type']);
            self::assertSame('appeal', $deadlines[2]['deadline_type']);

            $archived = $store->archive(1, 7, LvxuTestKit::stringValue($created, 'id'), ['version' => 2]);
            self::assertSame('archived', $archived['state']);
            self::assertSame([], $store->upcoming(1, 90), '归档案件不再进入期限提醒');
        } finally {
            $connection->close();
        }
    }

    public function testDeadlineUsesLocalBusinessDate(): void
    {
        $previousZone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(26), new FixedClock('2026-12-18 23:30:00'));
            $store->create(1, 7, [
                'docket_no' => 'T-1',
                'title' => '今日期限案件',
                'party_name' => '王某',
                'cause' => '合同纠纷',
                'stage' => 'evidence',
                'evidence_due_date' => '2026-12-19',
                'owner_name' => '赵律师',
            ]);
            $items = $store->upcoming(1, 1);
            self::assertCount(1, $items);
            self::assertSame('2026-12-19', $items[0]['due_date']);
            self::assertSame(0, $items[0]['days_left']);
        } finally {
            $connection->close();
            date_default_timezone_set($previousZone);
        }
    }

    public function testDuplicateDocketAndValidationFail(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(22), new FixedClock());
            $body = [
                'docket_no' => 'A-1',
                'title' => '测试案件',
                'party_name' => '王某',
                'cause' => '合同纠纷',
                'stage' => 'accepted',
                'owner_name' => '赵律师',
            ];
            $created = $store->create(1, 7, $body);
            try {
                $store->create(1, 7, $body);
                self::fail('重复案号应该被拒绝');
            } catch (LvxuException $error) {
                self::assertSame(422, $error->status);
                self::assertArrayHasKey('docket_no', $error->fields);
            }
            try {
                $store->create(1, 7, array_merge($body, ['docket_no' => 'A-2', 'stage' => 'bad']));
                self::fail('非法审理阶段应该被拒绝');
            } catch (LvxuException $error) {
                self::assertArrayHasKey('stage', $error->fields);
            }
            try {
                $store->search(1, ['state' => 'deleted']);
                self::fail('非法状态筛选应该被拒绝');
            } catch (LvxuException $error) {
                self::assertArrayHasKey('state', $error->fields);
            }
            try {
                $store->search(1, ['page' => '1.5']);
                self::fail('小数页码应该被拒绝');
            } catch (LvxuException $error) {
                self::assertArrayHasKey('page', $error->fields);
            }
            try {
                $store->create(1, 7, array_merge($body, ['docket_no' => 'A-3', 'id' => '9']));
                self::fail('未知字段应该被拒绝');
            } catch (LvxuException $error) {
                self::assertArrayHasKey('id', $error->fields);
            }
            try {
                $store->update(1, 7, LvxuTestKit::stringValue($created, 'id'), ['state' => 'archived', 'version' => 1]);
                self::fail('普通更新不能改变归档状态');
            } catch (LvxuException $error) {
                self::assertArrayHasKey('state', $error->fields);
            }
        } finally {
            $connection->close();
        }
    }

    public function testStaleVersionCannotOverwriteSavedChange(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(25), new FixedClock());
            $created = $store->create(1, 7, [
                'docket_no' => 'S-1',
                'title' => '并发案件',
                'party_name' => '王某',
                'cause' => '合同纠纷',
                'stage' => 'accepted',
                'owner_name' => '赵律师',
            ]);
            $caseId = LvxuTestKit::stringValue($created, 'id');
            $store->update(1, 7, $caseId, ['stage' => 'evidence', 'version' => 1]);
            try {
                $store->update(1, 8, $caseId, ['stage' => 'hearing', 'version' => 1]);
                self::fail('旧版本不能覆盖新修改');
            } catch (LvxuException $error) {
                self::assertSame(409, $error->status);
                self::assertSame('STALE_VERSION', $error->errorCode);
            }
            self::assertSame('evidence', $store->require(1, $caseId)['stage']);

            $store->archive(1, 7, $caseId, ['version' => 2]);
            try {
                $store->archive(1, 8, $caseId, ['version' => 1]);
                self::fail('旧版本归档不能按成功返回');
            } catch (LvxuException $error) {
                self::assertSame(409, $error->status);
                self::assertSame('STALE_VERSION', $error->errorCode);
            }
        } finally {
            $connection->close();
        }
    }

    public function testCaseBookLookupReadsRealRows(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(23), new FixedClock());
            $created = $store->create(1, 7, [
                'docket_no' => 'B-1',
                'title' => '买卖合同纠纷',
                'party_name' => '刘某',
                'cause' => '买卖合同纠纷',
                'stage' => 'accepted',
                'owner_name' => '陈律师',
                'note' => '案卷摘要内容',
            ]);
            $book = new CaseBookService($store);
            $found = $book->lookup(1, 'B-1');
            self::assertTrue($found['found']);
            self::assertSame('买卖合同纠纷', $found['title']);
            self::assertSame('案卷摘要内容', $found['summary']);
            self::assertFalse($book->lookup(1, 'B-2')['found']);
            self::assertSame($created['id'], $book->findCase(1, 'B-1')['id'] ?? null);

            $store->create(1, 7, [
                'docket_no' => 'B-3',
                'title' => '24 Hour Fitness 服务合同纠纷',
                'party_name' => '24 Hour Fitness',
                'cause' => '服务合同纠纷',
                'stage' => 'accepted',
                'owner_name' => '陈律师',
            ]);
            $numeric = $book->lookup(1, 'B-3');
            self::assertTrue($numeric['found']);
            self::assertStringNotContainsString('24 Hour Fitness', $numeric['title']);
        } finally {
            $connection->close();
        }
    }
}
