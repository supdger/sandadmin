<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Tests\Support\IntegrationTest;

final class TimeoutScanTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testReminderIsIdempotent(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11], ['minutes' => 1, 'action' => 'remind']), 'remindflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $this->makeDue($connection);

        $first = $engine->scanTimeouts(10);
        $second = $engine->scanTimeouts(10);

        self::assertSame(1, $first['reminded']);
        self::assertSame(0, $second['reminded']);
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_outbox WHERE instance_id = ? AND event_type = 'task_reminded'",
            [$instanceId],
        ));
    }

    #[DataProvider('drivers')]
    public function testRemindedTasksDoNotFillScanLimit(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('all', [11, 12], ['minutes' => 1, 'action' => 'remind']), 'remindlimit');
        $this->start($engine, $ids['definition_id']);
        $this->makeDue($connection);

        $first = $engine->scanTimeouts(10, 1);
        $second = $engine->scanTimeouts(10, 1);

        self::assertSame(1, $first['reminded']);
        self::assertSame(1, $second['reminded']);
    }

    #[DataProvider('drivers')]
    public function testEscalationMovesTaskOnce(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11], ['minutes' => 1, 'action' => 'escalate', 'escalate_to' => 13]), 'escalateflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $this->makeDue($connection);

        $first = $engine->scanTimeouts(10);
        $second = $engine->scanTimeouts(10);

        self::assertSame(1, $first['escalated']);
        self::assertSame(0, $second['escalated']);
        $detail = $engine->instanceDetail(10, $instanceId);
        self::assertSame('transferred', $detail['tasks'][0]['state']);
        self::assertSame('pending', $detail['tasks'][1]['state']);
        self::assertSame('13', (string) $detail['tasks'][1]['assignee_id']);
        self::assertSame('none', $detail['tasks'][1]['timeout_action']);
    }

    #[DataProvider('drivers')]
    public function testEscalationAllowsSameTargetAcrossSeats(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('all', [11, 12], ['minutes' => 1, 'action' => 'escalate', 'escalate_to' => 13]), 'escalateseats');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $this->makeDue($connection);

        $result = $engine->scanTimeouts(10);

        self::assertSame(2, $result['escalated']);
        $pending = [];
        foreach ($engine->instanceDetail(10, $instanceId)['tasks'] as $task) {
            if (($task['state'] ?? '') === 'pending') {
                $pending[] = $task;
            }
        }
        self::assertCount(2, $pending);
        self::assertSame(['13', '13'], array_map(static fn(array $task): string => (string) $task['assignee_id'], $pending));
    }

    #[DataProvider('drivers')]
    public function testSelfEscalationDoesNotStopScan(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $self = $this->publish($engine, $this->simpleFlow('any', [11], ['minutes' => 1, 'action' => 'escalate', 'escalate_to' => 11]), 'selfescalate');
        $normal = $this->publish($engine, $this->simpleFlow('any', [12], ['minutes' => 1, 'action' => 'escalate', 'escalate_to' => 13]), 'normalescalate');
        $this->start($engine, $self['definition_id']);
        $normalInstance = $this->start($engine, $normal['definition_id']);
        $this->makeDue($connection);

        $result = $engine->scanTimeouts(10);

        self::assertSame(1, $result['escalated']);
        $tasks = $engine->instanceDetail(10, (int) $normalInstance['id'])['tasks'];
        self::assertSame('13', (string) $tasks[1]['assignee_id']);
    }

    #[DataProvider('drivers')]
    public function testAutoApproveCompletesOnce(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11], ['minutes' => 1, 'action' => 'approve']), 'approveflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $this->makeDue($connection);

        $first = $engine->scanTimeouts(10);
        $second = $engine->scanTimeouts(10);

        self::assertSame(1, $first['approved']);
        self::assertSame(0, $second['approved']);
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
    }

    private function makeDue(object $connection): void
    {
        $connection->executeStatement(
            "UPDATE sand_workflow_task SET due_time = '2000-01-01 00:00:00' WHERE state = 'pending'",
        );
    }
}
