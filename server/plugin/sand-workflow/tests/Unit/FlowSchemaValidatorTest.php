<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Service\BranchPicker;
use SandWorkflow\Service\FlowSchemaValidator;

final class FlowSchemaValidatorTest extends TestCase
{
    public function testAcceptsValidFlow(): void
    {
        $flow = $this->validFlow();
        $normalized = (new FlowSchemaValidator())->validate($flow);

        self::assertSame('any', $normalized['nodes'][1]['mode']);
    }

    public function testAcceptsNumericStringUserIdsAndNormalizesThem(): void
    {
        $flow = $this->validFlow();
        $flow['nodes'][1]['assignees'] = ['11'];
        $flow['nodes'][1]['cc'] = ['15'];
        $flow['nodes'][1]['timeout'] = ['minutes' => 30, 'action' => 'escalate', 'escalate_to' => '19'];
        $normalized = (new FlowSchemaValidator())->validate($flow);

        self::assertSame([11], $normalized['nodes'][1]['assignees']);
        self::assertSame([15], $normalized['nodes'][1]['cc']);
        self::assertSame(19, $normalized['nodes'][1]['timeout']['escalate_to']);
    }

    public function testNormalizedFlowWithoutTimeoutCanValidateAgain(): void
    {
        $normalized = (new FlowSchemaValidator())->validate($this->validFlow());

        self::assertArrayNotHasKey('timeout', $normalized['nodes'][1]);
        $again = (new FlowSchemaValidator())->validate($normalized);
        self::assertSame('manager', $again['nodes'][1]['id']);
    }

    public function testRejectsCycle(): void
    {
        $flow = $this->validFlow();
        $flow['nodes'][1]['next'] = 'manager';

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('循环');
        (new FlowSchemaValidator())->validate($flow);
    }

    public function testRejectsUnreachableNode(): void
    {
        $flow = $this->validFlow();
        $flow['nodes'][] = ['id' => 'orphan', 'type' => 'end', 'name' => '孤立结束'];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('不可达');
        (new FlowSchemaValidator())->validate($flow);
    }

    public function testRejectsBrokenParallelJoin(): void
    {
        $flow = [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'split'],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行', 'nexts' => ['one', 'two'], 'join' => 'join'],
                ['id' => 'one', 'type' => 'approve', 'name' => '一审', 'assignees' => [11], 'mode' => 'any', 'next' => 'join'],
                ['id' => 'two', 'type' => 'approve', 'name' => '二审', 'assignees' => [12], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'join', 'type' => 'join', 'name' => '汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('并行分支');
        (new FlowSchemaValidator())->validate($flow);
    }

    public function testRejectsParallelConditionBypassingJoin(): void
    {
        $flow = [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'split'],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行', 'nexts' => ['gate', 'two'], 'join' => 'join'],
                [
                    'id' => 'gate',
                    'type' => 'condition',
                    'name' => '条件',
                    'branches' => [['when' => ['field' => 'amount', 'op' => 'gte', 'value' => 1000], 'next' => 'one']],
                    'else_next' => 'finish',
                ],
                ['id' => 'one', 'type' => 'approve', 'name' => '一审', 'assignees' => [11], 'mode' => 'any', 'next' => 'join'],
                ['id' => 'two', 'type' => 'approve', 'name' => '二审', 'assignees' => [12], 'mode' => 'any', 'next' => 'join'],
                ['id' => 'join', 'type' => 'join', 'name' => '汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('绕过汇聚');
        (new FlowSchemaValidator())->validate($flow);
    }

    public function testRejectsDirectRouteAroundParallelIntoJoin(): void
    {
        $flow = [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'decide'],
                [
                    'id' => 'decide',
                    'type' => 'condition',
                    'name' => '条件',
                    'branches' => [['when' => ['field' => 'amount', 'op' => 'gte', 'value' => 1000], 'next' => 'split']],
                    'else_next' => 'join',
                ],
                ['id' => 'split', 'type' => 'parallel', 'name' => '并行', 'nexts' => ['one', 'two'], 'join' => 'join'],
                ['id' => 'one', 'type' => 'approve', 'name' => '一审', 'assignees' => [11], 'mode' => 'any', 'next' => 'join'],
                ['id' => 'two', 'type' => 'approve', 'name' => '二审', 'assignees' => [12], 'mode' => 'any', 'next' => 'join'],
                ['id' => 'join', 'type' => 'join', 'name' => '汇聚', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('绕过并行');
        (new FlowSchemaValidator())->validate($flow);
    }

    public function testChoosesConditionBranch(): void
    {
        $node = [
            'branches' => [
                ['when' => ['field' => 'amount', 'op' => 'gte', 'value' => 1000], 'next' => 'boss'],
            ],
            'else_next' => 'finish',
        ];

        self::assertSame('boss', (new BranchPicker())->choose($node, ['amount' => 1000]));
        self::assertSame('finish', (new BranchPicker())->choose($node, ['amount' => 999]));
    }

    /** @return array<string, mixed> */
    private function validFlow(): array
    {
        return [
            'version' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'manager'],
                ['id' => 'manager', 'type' => 'approve', 'name' => '经理审批', 'assignees' => [11], 'mode' => 'any', 'next' => 'finish'],
                ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
            ],
        ];
    }
}
