<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Exception\ConflictException;
use SandWorkflow\Exception\ValidationException;
use SandWorkflow\Http\DefinitionController;
use SandWorkflow\Tests\Support\IntegrationTest;

final class IdempotencyTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testRepeatedWritesDoNotDuplicateRows(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);

        $firstPublish = $engine->publishDefinition(10, 'idemflow', '幂等流程', null, $this->simpleFlow('any', [11]), 100, 'publish-repeat-' . $driver);
        $secondPublish = $engine->publishDefinition(10, 'idemflow', '幂等流程', null, $this->simpleFlow('any', [11]), 100, 'publish-repeat-' . $driver);
        self::assertSame($firstPublish, $secondPublish);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM sand_workflow_version'));

        $startRequest = 'start-repeat-' . $driver;
        $variables = ['days' => 2];
        $firstStart = $engine->startInstance(10, (int) $firstPublish['definition_id'], null, $variables, '请假审批', 'leave', 'biz-1', 100, $startRequest);
        $secondStart = $engine->startInstance(10, (int) $firstPublish['definition_id'], null, $variables, '请假审批', 'leave', 'biz-1', 100, $startRequest);
        self::assertSame((string) $firstStart['id'], (string) $secondStart['id']);
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM sand_workflow_instance'));

        $task = $engine->instanceDetail(10, (int) $firstStart['id'])['tasks'][0];
        $approveRequest = 'approve-repeat-' . $driver;
        $engine->approve(10, (int) $task['id'], 11, '同意', $approveRequest);
        $engine->approve(10, (int) $task['id'], 11, '同意', $approveRequest);
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_record WHERE action = 'approve'",
        ));
    }
    #[DataProvider('drivers')]
    public function testPublishRevisionStaysOnPathDefinition(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'scopedflow');
        $definitionId = $ids['definition_id'];

        try {
            $engine->publishDefinition(10, 'otherflow', '其他流程', null, $this->simpleFlow('any', [11]), 100, 'wrong-scope-' . $driver, $definitionId);
            self::fail('路径定义与编码不一致时不能发布');
        } catch (ValidationException $error) {
            self::assertStringContainsString('不一致', $error->getMessage());
        }
        self::assertSame(0, (int) $connection->fetchOne("SELECT COUNT(*) FROM sand_workflow_definition WHERE code = 'otherflow'"));

        $second = $engine->publishDefinition(10, 'scopedflow', '范围流程', null, $this->simpleFlow('any', [12]), 100, 'right-scope-' . $driver, $definitionId);
        self::assertSame($definitionId, $second['definition_id']);
        self::assertSame(2, $second['revision']);
    }

    #[DataProvider('drivers')]
    public function testCreateIgnoresForeignDefinitionInput(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $controller = new DefinitionController($engine);
        $first = $controller->create([
            'org_id' => 10,
            'code' => 'createone',
            'name' => '第一个流程',
            'flow' => $this->simpleFlow('any', [11]),
            'actor_id' => 100,
            'request_id' => 'controller-one-' . $driver,
        ]);
        $second = $controller->create([
            'org_id' => 10,
            'code' => 'createtwo',
            'name' => '第二个流程',
            'flow' => $this->simpleFlow('any', [11]),
            'actor_id' => 100,
            'request_id' => 'controller-two-' . $driver,
            'definition_id' => $first['definition_id'],
        ]);

        self::assertNotSame($first['definition_id'], $second['definition_id']);
        self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM sand_workflow_definition WHERE code = 'createtwo'"));
    }

    #[DataProvider('drivers')]
    public function testReusedStartKeyWithDifferentContentConflicts(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'reuseflow');
        $requestId = 'start-reused-' . $driver;
        $engine->startInstance(10, $ids['definition_id'], null, ['days' => 1], '请假审批', 'leave', 'biz-1', 100, $requestId);

        $this->expectException(ConflictException::class);
        $engine->startInstance(10, $ids['definition_id'], null, ['days' => 2], '请假审批', 'leave', 'biz-1', 100, $requestId);
    }

}
