<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Exception\ConflictException;
use SandWorkflow\Exception\NotFoundException;
use SandWorkflow\Tests\Support\IntegrationTest;

final class ApprovalFlowTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testAnySignCompletesAndWritesOutbox(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11, 12]));
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $detail = $engine->instanceDetail(10, $instanceId);
        self::assertCount(2, $detail['tasks']);

        $taskId = (int) $detail['tasks'][0]['id'];
        $engine->approve(10, $taskId, 11, '同意', 'approve-' . $driver . '-any');
        $detail = $engine->instanceDetail(10, $instanceId);

        self::assertSame('completed', $detail['instance']['state']);
        self::assertSame('approved', $detail['tasks'][0]['state']);
        self::assertSame('cancelled', $detail['tasks'][1]['state']);
        self::assertGreaterThan(0, $this->countOutbox($connection, $instanceId));
    }

    #[DataProvider('drivers')]
    public function testAllSignWaitsForEverySeat(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('all', [11, 12], null), 'allsign');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $tasks = $engine->instanceDetail(10, $instanceId)['tasks'];

        $engine->approve(10, (int) $tasks[0]['id'], 11, '同意', 'all-one-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $tasks[1]['id'], 12, '同意', 'all-two-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testRatioSignCompletesAtThreshold(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $flow = $this->simpleFlow('ratio', [11, 12, 13]);
        $flow['nodes'][1]['ratio_percent'] = 60;
        $ids = $this->publish($engine, $flow, 'ratiosign');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $tasks = $engine->instanceDetail(10, $instanceId)['tasks'];

        $engine->approve(10, (int) $tasks[0]['id'], 11, '同意', 'ratio-one-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $tasks[1]['id'], 12, '同意', 'ratio-two-' . $driver);
        $detail = $engine->instanceDetail(10, $instanceId);
        self::assertSame('completed', $detail['instance']['state']);
        self::assertSame('cancelled', $detail['tasks'][2]['state']);
    }

    #[DataProvider('drivers')]
    public function testTransferMovesPendingTask(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'transfer');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $task = $engine->instanceDetail(10, $instanceId)['tasks'][0];

        $engine->transfer(10, (int) $task['id'], 11, 13, '请同事处理', 'transfer-' . $driver);
        $detail = $engine->instanceDetail(10, $instanceId);
        self::assertSame('transferred', $detail['tasks'][0]['state']);
        self::assertSame('pending', $detail['tasks'][1]['state']);
        self::assertSame('13', (string) $detail['tasks'][1]['assignee_id']);

        $engine->approve(10, (int) $detail['tasks'][1]['id'], 13, '同意', 'transfer-approve-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testReturnToPreviousNodeAndRunAgain(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->twoStepFlow(), 'returnflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $first = $engine->instanceDetail(10, $instanceId)['tasks'][0];
        $engine->approve(10, (int) $first['id'], 11, '一审通过', 'return-first-' . $driver);
        $second = $this->pendingTask($engine, $instanceId);
        self::assertSame('second', $second['node_key']);

        $engine->returnBack(10, (int) $second['id'], 12, 'first', '退回补充', 'return-back-' . $driver);
        $returnedFirst = $this->pendingTask($engine, $instanceId);
        self::assertSame('first', $returnedFirst['node_key']);
        self::assertSame('2', (string) $returnedFirst['epoch']);

        $engine->approve(10, (int) $returnedFirst['id'], 11, '补充后通过', 'return-first-again-' . $driver);
        $secondAgain = $this->pendingTask($engine, $instanceId);
        $engine->approve(10, (int) $secondAgain['id'], 12, '二审通过', 'return-second-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testWithdrawAndTerminate(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'closeflow');
        $withdrawn = $this->start($engine, $ids['definition_id']);
        $engine->withdraw(10, (int) $withdrawn['id'], 100, '不需要了', 'withdraw-' . $driver);
        self::assertSame('withdrawn', $engine->findInstance(10, (int) $withdrawn['id'])['state']);

        $terminated = $this->start($engine, $ids['definition_id']);
        $engine->terminate(10, (int) $terminated['id'], 99, '管理员终止', 'terminate-' . $driver);
        self::assertSame('terminated', $engine->findInstance(10, (int) $terminated['id'])['state']);
    }

    #[DataProvider('drivers')]
    public function testPreviousAllSignStageDoesNotCompleteNextStage(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $flow = [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'first'],
                ['id' => 'first', 'type' => 'approve', 'name' => '一审', 'assignees' => [11, 12], 'mode' => 'all', 'next' => 'second'],
                ['id' => 'second', 'type' => 'approve', 'name' => '二审', 'assignees' => [13, 14], 'mode' => 'all', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
        $ids = $this->publish($engine, $flow, 'stageall');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            $engine->approve(10, (int) $task['id'], (int) $task['assignee_id'], '一审通过', 'stage-first-' . $task['assignee_id'] . '-' . $driver);
        }
        $second = [];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending') {
                $second[] = $task;
            }
        }
        self::assertCount(2, $second);
        $engine->approve(10, (int) $second[0]['id'], (int) $second[0]['assignee_id'], '二审一人通过', 'stage-second-one-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        self::assertSame('second', $this->pendingTask($engine, $instanceId)['node_key']);
    }

    #[DataProvider('drivers')]
    public function testReturnedAllSignRequiresFreshEpochApprovals(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $flow = [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'first'],
                ['id' => 'first', 'type' => 'approve', 'name' => '一审', 'assignees' => [11, 12], 'mode' => 'all', 'next' => 'second'],
                ['id' => 'second', 'type' => 'approve', 'name' => '二审', 'assignees' => [13], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
        $ids = $this->publish($engine, $flow, 'returnall');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            $engine->approve(10, (int) $task['id'], (int) $task['assignee_id'], '一审通过', 'first-all-' . $task['assignee_id'] . '-' . $driver);
        }
        $second = $this->pendingTask($engine, $instanceId);
        $engine->returnBack(10, (int) $second['id'], 13, 'first', '退回重审', 'return-all-' . $driver);

        $returned = [];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending') {
                $returned[(string) $task['assignee_id']] = $task;
            }
        }
        self::assertCount(2, $returned);
        $engine->approve(10, (int) $returned['11']['id'], 11, '重审通过', 'return-all-one-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $returned['12']['id'], 12, '重审通过', 'return-all-two-' . $driver);
        self::assertSame('second', $this->pendingTask($engine, $instanceId)['node_key']);
    }

    #[DataProvider('drivers')]
    public function testOrgIsolation(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'orgflow');
        $instance = $this->start($engine, $ids['definition_id']);
        self::assertNull($engine->findInstance(20, (int) $instance['id']));
        $task = $engine->instanceDetail(10, (int) $instance['id'])['tasks'][0];

        $this->expectException(NotFoundException::class);
        $engine->approve(20, (int) $task['id'], 11, '越权审批', 'org-deny-' . $driver);
    }

    #[DataProvider('drivers')]
    public function testSecondApprovalAfterFinishConflicts(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'conflictflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $task = $engine->instanceDetail(10, (int) $instance['id'])['tasks'][0];
        $engine->approve(10, (int) $task['id'], 11, '同意', 'conflict-one-' . $driver);

        $this->expectException(ConflictException::class);
        $engine->approve(10, (int) $task['id'], 11, '重复审批', 'conflict-two-' . $driver);
    }

    /** @return array<string, mixed> */
    private function pendingTask(object $engine, int $instanceId): array
    {
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending') {
                return $task;
            }
        }
        self::fail('没有待办任务');
    }

    private function countOutbox(object $connection, int $instanceId): int
    {
        return (int) $connection->fetchOne('SELECT COUNT(*) FROM sand_workflow_outbox WHERE instance_id = ?', [$instanceId]);
    }
}
