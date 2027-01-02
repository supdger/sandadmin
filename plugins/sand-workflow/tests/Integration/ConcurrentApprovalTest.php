<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Tests\Support\IntegrationTest;

final class ConcurrentApprovalTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testConcurrentOrSignApprovalsCompleteExactlyOnce(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11, 12]), 'raceflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $tasks = $engine->instanceDetail(10, $instanceId)['tasks'];
        self::assertCount(2, $tasks);

        $startAt = microtime(true) + 0.4;
        $left = $this->startWorker($driver, (int) $tasks[0]['id'], 11, 'race-left-' . $driver, 7001, $startAt);
        $right = $this->startWorker($driver, (int) $tasks[1]['id'], 12, 'race-right-' . $driver, 7002, $startAt);
        $outputs = [$this->readWorker($left), $this->readWorker($right)];

        self::assertSame(1, count(array_filter($outputs, static fn(string $line): bool => trim($line) === 'success')), implode('|', $outputs));
        self::assertSame(1, count(array_filter($outputs, static fn(string $line): bool => str_starts_with($line, 'SandWorkflow\\Exception\\ConflictException:'))), implode('|', $outputs));
        self::assertSame('completed', $engine->findInstance(10, $instanceId)['state']);
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_record WHERE instance_id = ? AND action = 'approve'",
            [$instanceId],
        ));
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_outbox WHERE instance_id = ? AND event_type = 'instance_completed'",
            [$instanceId],
        ));
    }

    #[DataProvider('drivers')]
    public function testConcurrentSameTaskApprovalsCompleteExactlyOnce(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'sameraceflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $instanceId = (int) $instance['id'];
        $task = $engine->instanceDetail(10, $instanceId)['tasks'][0];

        $startAt = microtime(true) + 0.4;
        $left = $this->startWorker($driver, (int) $task['id'], 11, 'same-left-' . $driver, 7101, $startAt);
        $right = $this->startWorker($driver, (int) $task['id'], 11, 'same-right-' . $driver, 7102, $startAt);
        $outputs = [$this->readWorker($left), $this->readWorker($right)];

        self::assertSame(1, count(array_filter($outputs, static fn(string $line): bool => trim($line) === 'success')), implode('|', $outputs));
        self::assertSame(1, count(array_filter($outputs, static fn(string $line): bool => str_starts_with($line, 'SandWorkflow\\Exception\\ConflictException:'))), implode('|', $outputs));
        self::assertSame(1, (int) $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_workflow_record WHERE instance_id = ? AND action = 'approve'",
            [$instanceId],
        ));
    }

    /** @return array{0: resource, 1: resource} */
    private function startWorker(string $driver, int $taskId, int $actorId, string $requestId, int $nodeId, float $startAt): array
    {
        $command = [
            PHP_BINARY,
            __DIR__ . '/approve-worker.php',
            $driver,
            (string) $taskId,
            (string) $actorId,
            $requestId,
            (string) $nodeId,
            (string) $startAt,
        ];
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            self::fail('无法启动并发审批进程');
        }

        return [$process, $pipes[1], $pipes[2]];
    }

    /** @param array{0: resource, 1: resource, 2: resource} $worker */
    private function readWorker(array $worker): string
    {
        $output = stream_get_contents($worker[1]);
        $error = stream_get_contents($worker[2]);
        fclose($worker[1]);
        fclose($worker[2]);
        proc_close($worker[0]);
        $text = trim((string) $output);
        if ($text === '') {
            $text = trim((string) $error);
        }

        return $text === '' ? 'no-output' : explode("\n", $text)[0];
    }
}
