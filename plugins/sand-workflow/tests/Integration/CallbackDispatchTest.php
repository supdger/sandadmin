<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Infra\WorkflowStore;
use SandWorkflow\Infra\SystemClock;
use SandWorkflow\Service\CallbackSigner;
use SandWorkflow\Service\HttpEventSender;
use SandWorkflow\Service\OutboxDispatcher;
use SandWorkflow\Tests\Support\IntegrationTest;

final class CallbackDispatchTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testTerminalEventRetriesAndArrivesWithValidSignature(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'callbackflow');
        $instance = $this->start($engine, $ids['definition_id']);
        $task = $engine->instanceDetail(10, (int) $instance['id'])['tasks'][0];
        $engine->approve(10, (int) $task['id'], 11, '同意', 'callback-approve-' . $driver);

        $store = new WorkflowStore($connection);
        $dispatcher = new OutboxDispatcher($store, new CallbackSigner(), new SystemClock());
        $secret = 'callback-secret-' . $driver;
        $failed = $dispatcher->dispatchPending(10, new HttpEventSender('http://127.0.0.1:18999/callback', 1), $secret, 'test-key');
        self::assertSame(0, $failed['sent']);
        self::assertSame(1, $failed['failed']);
        $row = $connection->fetchAssociative("SELECT state, attempt_count FROM sand_workflow_outbox WHERE event_type = 'instance_completed'");
        self::assertSame('failed', $row['state']);
        self::assertSame(1, (int) $row['attempt_count']);

        $capture = sys_get_temp_dir() . '/sandwf-callback-' . $driver . '-' . getmypid() . '.json';
        if (is_file($capture)) {
            unlink($capture);
        }
        $server = $this->startCallbackServer($capture);
        try {
            $sent = $dispatcher->dispatchPending(10, new HttpEventSender('http://127.0.0.1:18090/callback', 2), $secret, 'test-key');
            self::assertSame(1, $sent['sent']);
            self::assertSame(0, $sent['failed']);
            self::assertFileExists($capture);
            $captured = json_decode((string) file_get_contents($capture), true);
            self::assertIsArray($captured);
            self::assertTrue((new CallbackSigner())->verify((string) $captured['body'], $captured['headers'], $secret));
            $event = json_decode((string) $captured['body'], true);
            self::assertSame('sand-workflow-terminal-v1', $event['spec_version']);
            self::assertSame('instance_completed', $event['event_type']);
            self::assertSame('completed', $event['terminal_state']);
            self::assertSame((string) $instance['id'], $event['instance_id']);
            self::assertSame('leave', $event['business_type']);
            self::assertSame('biz-1', $event['business_id']);
            $state = $connection->fetchAssociative("SELECT state, attempt_count FROM sand_workflow_outbox WHERE event_type = 'instance_completed'");
            self::assertSame('sent', $state['state']);
            self::assertSame(1, (int) $state['attempt_count']);
        } finally {
            $this->stopCallbackServer($server);
            if (is_file($capture)) {
                unlink($capture);
            }
        }
    }

    /** @return array{process: resource} */
    private function startCallbackServer(string $capture): array
    {
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:18090', dirname(__DIR__) . '/callback-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes,
            dirname(__DIR__, 2),
            ['SAND_WORKFLOW_CALLBACK_CAPTURE' => $capture],
        );
        if (!is_resource($process)) {
            self::fail('无法启动回调接收服务');
        }
        $server = ['process' => $process];
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', 18090, $errno, $error, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                return $server;
            }
            usleep(100000);
        }
        $this->stopCallbackServer($server);
        self::fail('回调接收服务未就绪');
    }

    /** @param array{process: resource} $server */
    private function stopCallbackServer(array $server): void
    {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }
}
