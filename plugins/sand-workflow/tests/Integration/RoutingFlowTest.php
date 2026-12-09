<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Tests\Support\IntegrationTest;

final class RoutingFlowTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testConditionBranchSelectsPath(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->conditionFlow(), 'conditionflow');

        $small = $this->start($engine, $ids['definition_id'], ['amount' => 100]);
        self::assertSame('completed', $engine->findInstance(10, (int) $small['id'])['state']);

        $large = $this->start($engine, $ids['definition_id'], ['amount' => 1000]);
        $task = $this->pendingTask($engine, (int) $large['id']);
        self::assertSame('boss', $task['node_key']);
        $engine->approve(10, (int) $task['id'], 21, '同意', 'condition-approve-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, (int) $large['id'])['state']);
    }

    #[DataProvider('drivers')]
    public function testParallelBranchesJoinAfterBothApprovals(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->parallelFlow(), 'parallelflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $tasks = $engine->instanceDetail(10, $instanceId)['tasks'];
        self::assertCount(2, $tasks);

        $engine->approve(10, (int) $tasks[0]['id'], (int) $tasks[0]['assignee_id'], '同意', 'parallel-one-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $tasks[1]['id'], (int) $tasks[1]['assignee_id'], '同意', 'parallel-two-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testReturnInsideParallelBranchKeepsJoinContext(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->parallelReturnFlow(), 'parallelreturn');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];

        $first = $this->pendingTaskAt($engine, $instanceId, 'finance_first');
        $engine->approve(10, (int) $first['id'], 31, '财务一审通过', 'parallel-return-first-' . $driver);
        $second = $this->pendingTaskAt($engine, $instanceId, 'finance_second');
        $engine->returnBack(10, (int) $second['id'], 31, 'finance_first', '退回财务一审', 'parallel-return-back-' . $driver);

        $firstAgain = $this->pendingTaskAt($engine, $instanceId, 'finance_first');
        self::assertSame('2', (string) $firstAgain['epoch']);
        $engine->approve(10, (int) $firstAgain['id'], 31, '财务重审通过', 'parallel-return-first-again-' . $driver);
        $secondAgain = $this->pendingTaskAt($engine, $instanceId, 'finance_second');
        $engine->approve(10, (int) $secondAgain['id'], 31, '财务二审通过', 'parallel-return-second-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);

        $people = $this->pendingTaskAt($engine, $instanceId, 'people');
        $engine->approve(10, (int) $people['id'], 32, '人事通过', 'parallel-return-people-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testNestedParallelBranchesRejoinOuterJoin(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->nestedParallelFlow(), 'nestedparallel');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];

        foreach (['inner_a' => 41, 'inner_b' => 42] as $nodeKey => $actorId) {
            $task = $this->pendingTaskAt($engine, $instanceId, $nodeKey);
            $engine->approve(10, (int) $task['id'], $actorId, '内层通过', 'nested-' . $nodeKey . '-' . $driver);
        }
        $leftDone = $this->pendingTaskAt($engine, $instanceId, 'left_done');
        $engine->approve(10, (int) $leftDone['id'], 43, '左线完成', 'nested-left-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);

        $right = $this->pendingTaskAt($engine, $instanceId, 'right');
        $engine->approve(10, (int) $right['id'], 44, '右线完成', 'nested-right-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    #[DataProvider('drivers')]
    public function testSharedNestedJoinKeepsExecutionsSeparate(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->sharedNestedFlow(), 'sharednested');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];

        foreach (['left_gate' => 51, 'right_gate' => 52] as $nodeKey => $actorId) {
            $gate = $this->pendingTaskAt($engine, $instanceId, $nodeKey);
            $engine->approve(10, (int) $gate['id'], $actorId, '进入内层', 'shared-gate-' . $nodeKey . '-' . $driver);
        }
        $inner = [];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending' && in_array((string) $task['node_key'], ['inner_a', 'inner_b'], true)) {
                $inner[] = $task;
            }
        }
        self::assertCount(4, $inner);

        $engine->approve(10, (int) $inner[0]['id'], (int) $inner[0]['assignee_id'], '先到一支', 'shared-one-' . $driver);
        $engine->approve(10, (int) $inner[2]['id'], (int) $inner[2]['assignee_id'], '另一执行先到', 'shared-two-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $inner[1]['id'], (int) $inner[1]['assignee_id'], '第一执行补齐', 'shared-three-' . $driver);
        self::assertSame('running', $engine->findInstance(10, $instanceId)['state']);
        $engine->approve(10, (int) $inner[3]['id'], (int) $inner[3]['assignee_id'], '第二执行补齐', 'shared-four-' . $driver);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
        self::assertSame(2, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_outbox WHERE instance_id = ? AND event_key LIKE '%join:inner_join:parent:%'",
            [$instanceId],
        ));
    }

    #[DataProvider('drivers')]
    public function testReturnFollowsActualRouteAroundSkippedParallel(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->skippableParallelFlow(), 'skippableparallel');
        $direct = $this->start($engine, $ids['definition_id'], ['amount' => 1]);
        $directId = (int) $direct['id'];
        $directFirst = $this->pendingTaskAt($engine, $directId, 'first');
        $engine->approve(10, (int) $directFirst['id'], 61, '一审通过', 'skip-first-direct-' . $driver);
        $second = $this->pendingTaskAt($engine, $directId, 'second');
        $engine->returnBack(10, (int) $second['id'], 61, 'first', '直接路线退回', 'skip-return-direct-' . $driver);
        self::assertSame('first', $this->pendingTaskAt($engine, $directId, 'first')['node_key']);

        $through = $this->start($engine, $ids['definition_id'], ['amount' => 1000]);
        $throughId = (int) $through['id'];
        $throughFirst = $this->pendingTaskAt($engine, $throughId, 'first');
        $engine->approve(10, (int) $throughFirst['id'], 61, '一审通过', 'skip-first-through-' . $driver);
        foreach (['side_a' => 62, 'side_b' => 63] as $nodeKey => $actorId) {
            $side = $this->pendingTaskAt($engine, $throughId, $nodeKey);
            $engine->approve(10, (int) $side['id'], $actorId, '支线通过', 'skip-side-' . $nodeKey . '-' . $driver);
        }
        $throughSecond = $this->pendingTaskAt($engine, $throughId, 'second');
        try {
            $engine->returnBack(10, (int) $throughSecond['id'], 61, 'first', '跨并行退回', 'skip-return-cross-' . $driver);
            self::fail('穿过并行块后不能退回并行前节点');
        } catch (ValidationException $error) {
            self::assertStringContainsString('并行边界', $error->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function conditionFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'decide'],
                [
                    'id' => 'decide',
                    'type' => 'condition',
                    'name' => '金额判断',
                    'branches' => [
                        ['when' => ['field' => 'amount', 'op' => 'gte', 'value' => 1000], 'next' => 'boss'],
                    ],
                    'else_next' => 'finish',
                ],
                ['id' => 'boss', 'type' => 'approve', 'name' => '负责人审批', 'assignees' => [21], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function parallelFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'split'],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行审批', 'nexts' => ['finance', 'people'], 'join' => 'gather'],
                ['id' => 'finance', 'type' => 'approve', 'name' => '财务审批', 'assignees' => [31], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'people', 'type' => 'approve', 'name' => '人事审批', 'assignees' => [32], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'gather', 'type' => 'join', 'name' => '汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function parallelReturnFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'split'],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行审批', 'nexts' => ['finance_first', 'people'], 'join' => 'gather'],
                ['id' => 'finance_first', 'type' => 'approve', 'name' => '财务一审', 'assignees' => [31], 'mode' => 'any', 'next' => 'finance_second'],
                ['id' => 'finance_second', 'type' => 'approve', 'name' => '财务二审', 'assignees' => [31], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'people', 'type' => 'approve', 'name' => '人事审批', 'assignees' => [32], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'gather', 'type' => 'join', 'name' => '汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function skippableParallelFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'first'],
                ['id' => 'first', 'type' => 'approve', 'name' => '一审', 'assignees' => [61], 'mode' => 'any', 'next' => 'decide'],
                [
                    'id' => 'decide',
                    'type' => 'condition',
                    'name' => '是否并行',
                    'branches' => [['when' => ['field' => 'amount', 'op' => 'gte', 'value' => 1000], 'next' => 'split']],
                    'else_next' => 'second',
                ],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行块', 'nexts' => ['side_a', 'side_b'], 'join' => 'gather'],
                ['id' => 'side_a', 'type' => 'approve', 'name' => '支线甲', 'assignees' => [62], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'side_b', 'type' => 'approve', 'name' => '支线乙', 'assignees' => [63], 'mode' => 'any', 'next' => 'gather'],
                ['id' => 'gather', 'type' => 'join', 'name' => '并行汇聚', 'next' => 'second'],
                ['id' => 'second', 'type' => 'approve', 'name' => '二审', 'assignees' => [61], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function sharedNestedFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'outer_split'],
                ['id' => 'outer_split', 'type' => 'parallel', 'name' => '外层并行', 'nexts' => ['left_gate', 'right_gate'], 'join' => 'outer_join'],
                ['id' => 'left_gate', 'type' => 'approve', 'name' => '左入口', 'assignees' => [51], 'mode' => 'any', 'next' => 'inner_split'],
                ['id' => 'right_gate', 'type' => 'approve', 'name' => '右入口', 'assignees' => [52], 'mode' => 'any', 'next' => 'inner_split'],
                ['id' => 'inner_split', 'type' => 'parallel', 'name' => '共享内层并行', 'nexts' => ['inner_a', 'inner_b'], 'join' => 'inner_join'],
                ['id' => 'inner_a', 'type' => 'approve', 'name' => '内层甲', 'assignees' => [53], 'mode' => 'any', 'next' => 'inner_join'],
                ['id' => 'inner_b', 'type' => 'approve', 'name' => '内层乙', 'assignees' => [54], 'mode' => 'any', 'next' => 'inner_join'],
                ['id' => 'inner_join', 'type' => 'join', 'name' => '共享内层汇聚', 'next' => 'outer_join'],
                ['id' => 'outer_join', 'type' => 'join', 'name' => '外层汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function nestedParallelFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'outer_split'],
                ['id' => 'outer_split', 'type' => 'parallel', 'name' => '外层并行', 'nexts' => ['inner_split', 'right'], 'join' => 'outer_join'],
                ['id' => 'inner_split', 'type' => 'parallel', 'name' => '内层并行', 'nexts' => ['inner_a', 'inner_b'], 'join' => 'inner_join'],
                ['id' => 'inner_a', 'type' => 'approve', 'name' => '内层甲', 'assignees' => [41], 'mode' => 'any', 'next' => 'inner_join'],
                ['id' => 'inner_b', 'type' => 'approve', 'name' => '内层乙', 'assignees' => [42], 'mode' => 'any', 'next' => 'inner_join'],
                ['id' => 'inner_join', 'type' => 'join', 'name' => '内层汇聚', 'next' => 'left_done'],
                ['id' => 'left_done', 'type' => 'approve', 'name' => '左线收尾', 'assignees' => [43], 'mode' => 'any', 'next' => 'outer_join'],
                ['id' => 'right', 'type' => 'approve', 'name' => '右线审批', 'assignees' => [44], 'mode' => 'any', 'next' => 'outer_join'],
                ['id' => 'outer_join', 'type' => 'join', 'name' => '外层汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function pendingTaskAt(object $engine, int $instanceId, string $nodeKey): array
    {
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending' && ($task['node_key'] ?? '') === $nodeKey) {
                return $task;
            }
        }
        self::fail('没有待办任务：' . $nodeKey);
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
}
