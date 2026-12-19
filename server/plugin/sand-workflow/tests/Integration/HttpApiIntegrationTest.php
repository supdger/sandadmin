<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use SandWorkflow\Tests\Support\IntegrationTest;

final class HttpApiIntegrationTest extends IntegrationTest
{
    /** @return list<list<string>> */
    public static function drivers(): array
    {
        return [['pgsql'], ['mysql']];
    }

    #[DataProvider('drivers')]
    public function testHttpApprovalLoopAndTerminalEvents(string $driver): void
    {
        [$connection] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $server = $this->startHttpServer($driver);
        try {
            $flow = [
                'version' => 1,
                'nodes' => [
                    ['id' => 'start', 'type' => 'start', 'name' => '开始', 'next' => 'first'],
                    ['id' => 'first', 'type' => 'approve', 'name' => '一审', 'assignees' => [11, 12], 'cc' => [15], 'mode' => 'all', 'next' => 'second'],
                    ['id' => 'second', 'type' => 'approve', 'name' => '二审', 'assignees' => [13], 'mode' => 'any', 'next' => 'finish'],
                    ['id' => 'finish', 'type' => 'end', 'name' => '结束'],
                ],
            ];
            $created = $this->http($server, 'POST', '/definitions', [
                'code' => 'httpleave',
                'name' => '请假流程',
                'description' => 'HTTP 集成测试流程',
                'flow' => $flow,
            ], 99, 10, 'http-publish-' . $driver);
            self::assertSame(200, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
            $definitionId = (string) $created['body']['data']['definition_id'];
            self::assertMatchesRegularExpression('/^[0-9]+$/', $definitionId);

            $listed = $this->http($server, 'GET', '/definitions?limit=1', [], 99, 10);
            self::assertSame(200, $listed['status']);
            self::assertSame($definitionId, $listed['body']['data']['items'][0]['id']);
            self::assertNull($listed['body']['data']['next_cursor']);

            $instance = $this->startInstance($server, $definitionId, 'complete-' . $driver);
            $instanceId = (string) $instance['id'];
            $todo11 = $this->http($server, 'GET', '/tasks?view=todo', [], 11, 10);
            self::assertCount(1, $todo11['body']['data']['items']);
            $first11 = (string) $todo11['body']['data']['items'][0]['id'];
            self::assertIsString($first11);
            $add = $this->http($server, 'POST', '/tasks/' . $first11 . '/add-signs', ['target_user_ids' => [16], 'comment' => '补充会签'], 11, 10, 'addsign-' . $driver);
            self::assertSame(200, $add['status'], json_encode($add['body'], JSON_UNESCAPED_UNICODE));
            $this->approveFirstSeat($server, $first11, 11, 'approve-first-11-' . $driver);
            $first12 = (string) $this->http($server, 'GET', '/tasks?view=todo', [], 12, 10)['body']['data']['items'][0]['id'];
            $first16 = (string) $this->http($server, 'GET', '/tasks?view=todo', [], 16, 10)['body']['data']['items'][0]['id'];
            $this->approveFirstSeat($server, $first12, 12, 'approve-first-12-' . $driver);
            $this->approveFirstSeat($server, $first16, 16, 'approve-first-16-' . $driver);

            $second = $this->http($server, 'GET', '/tasks?view=todo', [], 13, 10)['body']['data']['items'][0];
            self::assertSame('second', $second['node_key']);
            $returned = $this->http($server, 'POST', '/tasks/' . $second['id'] . '/returns', ['target_node' => 'first', 'comment' => '退回补充'], 13, 10, 'return-' . $driver);
            self::assertSame(200, $returned['status']);
            foreach ([11, 12] as $actor) {
                $task = $this->http($server, 'GET', '/tasks?view=todo', [], $actor, 10)['body']['data']['items'][0];
                self::assertSame('first', $task['node_key']);
                self::assertSame(2, $task['epoch']);
                $this->approveFirstSeat($server, (string) $task['id'], $actor, 'approve-again-' . $actor . '-' . $driver);
            }
            $secondAgain = $this->http($server, 'GET', '/tasks?view=todo', [], 13, 10)['body']['data']['items'][0];
            $transfer = $this->http($server, 'POST', '/tasks/' . $secondAgain['id'] . '/transfers', ['target_user_id' => 14, 'comment' => '转交同事'], 13, 10, 'transfer-' . $driver);
            self::assertSame(200, $transfer['status']);
            $transferred = $this->http($server, 'GET', '/tasks?view=todo', [], 14, 10)['body']['data']['items'][0];
            $approved = $this->http($server, 'POST', '/tasks/' . $transferred['id'] . '/approvals', ['comment' => '同意'], 14, 10, 'approve-final-' . $driver);
            self::assertSame(200, $approved['status']);

            $detail = $this->http($server, 'GET', '/instances/' . $instanceId, [], 100, 10);
            self::assertSame('completed', $detail['body']['data']['instance']['state']);
            $events = array_column($detail['body']['data']['events'], 'event_type');
            self::assertContains('instance_completed', $events);
            $timeline = $this->http($server, 'GET', '/instances/' . $instanceId . '/timeline', [], 100, 10);
            self::assertSame(200, $timeline['status']);
            self::assertNotCount(0, $timeline['body']['data']['items']);
            foreach ($timeline['body']['data']['items'] as $entry) {
                foreach (['kind', 'id', 'node_key', 'node_name', 'action', 'actor_id', 'create_time'] as $field) {
                    self::assertArrayHasKey($field, $entry);
                }
                self::assertIsString($entry['id']);
            }
            self::assertContains('approve', array_column($timeline['body']['data']['items'], 'action'));
            self::assertContains('return', array_column($timeline['body']['data']['items'], 'action'));
            self::assertContains('transfer', array_column($timeline['body']['data']['items'], 'action'));
            $cc = $this->http($server, 'GET', '/tasks?view=cc', [], 15, 10);
            self::assertNotCount(0, $cc['body']['data']['items']);
            $copyId = (string) $cc['body']['data']['items'][0]['id'];
            self::assertSame(200, $this->http($server, 'POST', '/copies/' . $copyId . '/read', [], 15, 10, 'copy-read-' . $driver)['status']);

            $rejected = $this->startInstance($server, $definitionId, 'reject-' . $driver);
            $rejectTask = $this->http($server, 'GET', '/tasks?view=todo', [], 11, 10)['body']['data']['items'][0];
            $reject = $this->http($server, 'POST', '/tasks/' . $rejectTask['id'] . '/rejections', ['comment' => '不同意'], 11, 10, 'reject-' . $driver);
            self::assertSame(200, $reject['status']);
            self::assertSame('rejected', $this->http($server, 'GET', '/instances/' . $rejected['id'], [], 100, 10)['body']['data']['instance']['state']);
            self::assertContains('instance_rejected', array_column($this->http($server, 'GET', '/instances/' . $rejected['id'], [], 100, 10)['body']['data']['events'], 'event_type'));

            $withdrawn = $this->startInstance($server, $definitionId, 'withdraw-' . $driver);
            $withdraw = $this->http($server, 'POST', '/instances/' . $withdrawn['id'] . '/withdrawals', ['comment' => '不需要了'], 100, 10, 'withdraw-' . $driver);
            self::assertSame(200, $withdraw['status']);
            self::assertContains('instance_withdrawn', array_column($this->http($server, 'GET', '/instances/' . $withdrawn['id'], [], 100, 10)['body']['data']['events'], 'event_type'));
        } finally {
            $this->stopHttpServer($server);
        }
    }

    #[DataProvider('drivers')]
    public function testHttpDefinitionCrudAndVersionLifecycle(string $driver): void
    {
        [$connection] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $server = $this->startHttpServer($driver);
        try {
            $flow = $this->simpleFlow('any', [11]);
            $created = $this->http($server, 'POST', '/definitions', ['code' => 'crudflow', 'name' => '第一版', 'flow' => $flow], 99, 10, 'crud-create-' . $driver);
            self::assertSame(200, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
            $definitionId = (string) $created['body']['data']['definition_id'];
            $firstVersionId = (string) $created['body']['data']['version_id'];
            $createBody = ['code' => 'crudflow', 'name' => '第一版', 'flow' => $flow];
            $repeatedCreate = $this->http($server, 'POST', '/definitions', $createBody, 99, 10, 'crud-create-' . $driver);
            self::assertSame(200, $repeatedCreate['status']);
            self::assertSame($definitionId, (string) $repeatedCreate['body']['data']['definition_id']);
            self::assertSame($firstVersionId, (string) $repeatedCreate['body']['data']['version_id']);
            $duplicateCreate = $this->http($server, 'POST', '/definitions', $createBody, 99, 10, 'crud-create-other-' . $driver);
            self::assertSame(409, $duplicateCreate['status']);

            $updateResult = $this->http($server, 'PUT', '/definitions/' . $definitionId, ['name' => '改名流程', 'description' => '第二阶段'], 99, 10, 'crud-update-' . $driver);
            self::assertSame(200, $updateResult['status']);
            self::assertSame('改名流程', $updateResult['body']['data']['name']);
            $disabled = $this->http($server, 'POST', '/definitions/' . $definitionId . '/disable', [], 99, 10, 'crud-disable-' . $driver);
            self::assertSame(2, $disabled['body']['data']['status']);
            $enabled = $this->http($server, 'POST', '/definitions/' . $definitionId . '/enable', [], 99, 10, 'crud-enable-' . $driver);
            self::assertSame(1, $enabled['body']['data']['status']);

            $second = $this->http($server, 'POST', '/definitions/' . $definitionId . '/versions', ['name' => '第二版流程', 'description' => '第二版说明', 'flow' => $this->simpleFlow('any', [12])], 99, 10, 'crud-publish-' . $driver);
            self::assertSame(200, $second['status']);
            self::assertSame(2, $second['body']['data']['revision']);
            $afterPublish = $this->http($server, 'GET', '/definitions/' . $definitionId, [], 99, 10);
            self::assertSame('第二版流程', $afterPublish['body']['data']['definition']['name']);
            self::assertSame('第二版说明', $afterPublish['body']['data']['definition']['description']);
            $versions = $this->http($server, 'GET', '/definitions/' . $definitionId . '/versions', [], 99, 10);
            self::assertCount(2, $versions['body']['data']['items']);
            $versionDetail = $this->http($server, 'GET', '/definitions/' . $definitionId . '/versions/' . $second['body']['data']['version_id'], [], 99, 10);
            self::assertSame('approve', $versionDetail['body']['data']['flow']['nodes'][1]['type']);
            $retired = $this->http($server, 'POST', '/definitions/' . $definitionId . '/versions/' . $firstVersionId . '/disable', [], 99, 10, 'crud-retire-' . $driver);
            self::assertSame(200, $retired['status'], json_encode($retired['body'], JSON_UNESCAPED_UNICODE));
            self::assertSame('retired', $retired['body']['data']['state']);

            $deleted = $this->http($server, 'DELETE', '/definitions/' . $definitionId, [], 99, 10, 'crud-delete-' . $driver);
            self::assertSame(200, $deleted['status']);
            self::assertSame(404, $this->http($server, 'GET', '/definitions/' . $definitionId, [], 99, 10)['status']);
        } finally {
            $this->stopHttpServer($server);
        }
    }

    #[DataProvider('drivers')]
    public function testHttpOrgIsolationAndForbiddenActor(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'isolatehttp');
        $instance = $this->start($engine, $ids['definition_id']);
        $task = $engine->instanceDetail(10, (int) $instance['id'])['tasks'][0];
        $server = $this->startHttpServer($driver);
        try {
            $foreignRead = $this->http($server, 'GET', '/instances/' . $instance['id'], [], 100, 20);
            self::assertSame(404, $foreignRead['status']);
            self::assertSame('SAND_WORKFLOW_NOT_FOUND', $foreignRead['body']['code']);
            $foreignApprove = $this->http($server, 'POST', '/tasks/' . $task['id'] . '/approvals', [], 11, 20, 'foreign-approve-' . $driver);
            self::assertSame(404, $foreignApprove['status']);
            $wrongActor = $this->http($server, 'POST', '/tasks/' . $task['id'] . '/approvals', [], 12, 10, 'wrong-actor-' . $driver);
            self::assertSame(403, $wrongActor['status']);
            self::assertSame('SAND_WORKFLOW_FORBIDDEN', $wrongActor['body']['code']);
        } finally {
            $this->stopHttpServer($server);
        }
    }

    #[DataProvider('drivers')]
    public function testHttpIdempotentRetryKeepsSameInstance(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11]), 'idemhttp');
        $server = $this->startHttpServer($driver);
        try {
            $key = 'http-start-repeat-' . $driver;
            $body = ['definition_id' => (string) $ids['definition_id'], 'title' => '请假审批', 'business_type' => 'leave', 'business_id' => 'biz-http', 'variables' => ['days' => 1]];
            $first = $this->http($server, 'POST', '/instances', $body, 100, 10, $key);
            $second = $this->http($server, 'POST', '/instances', $body, 100, 10, $key);
            self::assertSame(200, $first['status']);
            self::assertSame(200, $second['status']);
            self::assertSame($first['body']['data']['id'], $second['body']['data']['id']);
            self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM sand_workflow_instance'));
            $changed = $body;
            $changed['variables'] = ['days' => 2];
            $conflict = $this->http($server, 'POST', '/instances', $changed, 100, 10, $key);
            self::assertSame(409, $conflict['status']);

            $instance = $this->startInstance($server, (string) $ids['definition_id'], 'action-repeat-' . $driver);
            $task = null;
            foreach ($this->http($server, 'GET', '/tasks?view=todo&limit=100', [], 11, 10)['body']['data']['items'] as $row) {
                if ((string) $row['instance_id'] === (string) $instance['id']) {
                    $task = $row;
                    break;
                }
            }
            self::assertIsArray($task);
            $actionKey = 'http-action-repeat-' . $driver;
            $path = '/tasks/' . $task['id'] . '/approvals';
            $firstAction = $this->http($server, 'POST', $path, ['comment' => '同意'], 11, 10, $actionKey);
            $repeatAction = $this->http($server, 'POST', $path, ['comment' => '同意'], 11, 10, $actionKey);
            self::assertSame(200, $firstAction['status']);
            self::assertSame(200, $repeatAction['status']);
            self::assertSame(1, (int) $connection->fetchOne("SELECT COUNT(*) FROM sand_workflow_record WHERE request_id = ?", [$actionKey]));
            $changedAction = $this->http($server, 'POST', $path, ['comment' => '换一条意见'], 11, 10, $actionKey);
            self::assertSame(409, $changedAction['status']);
            self::assertSame('completed', $engine->findInstance(10, (int) $instance['id'])['state']);
        } finally {
            $this->stopHttpServer($server);
        }
    }

    #[DataProvider('drivers')]
    public function testConcurrentHttpApprovalsUseSeparateConnectionsAndLoseOne(string $driver): void
    {
        [$connection, $engine] = $this->engine($driver);
        $this->resetDatabase($connection, $driver);
        $ids = $this->publish($engine, $this->simpleFlow('any', [11, 12]), 'httprace');
        $instance = $this->start($engine, $ids['definition_id']);
        $tasks = $engine->instanceDetail(10, (int) $instance['id'])['tasks'];
        $server = $this->startHttpServer($driver);
        try {
            $startAt = microtime(true) + 0.3;
            $left = $this->startHttpWorker($server['port'], (int) $tasks[0]['id'], 11, 'race-http-left-' . $driver, $startAt);
            $right = $this->startHttpWorker($server['port'], (int) $tasks[1]['id'], 12, 'race-http-right-' . $driver, $startAt);
            $statuses = [$this->readHttpWorker($left), $this->readHttpWorker($right)];
            sort($statuses);
            self::assertSame(['200', '409'], $statuses, implode('|', $statuses));
            self::assertSame('completed', $engine->findInstance(10, (int) $instance['id'])['state']);
            self::assertSame(1, (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM sand_workflow_outbox WHERE instance_id = ? AND event_type = 'instance_completed'",
                [(int) $instance['id']],
            ));
        } finally {
            $this->stopHttpServer($server);
        }
    }

    /** @return array{0: resource, 1: resource} */
    private function startHttpWorker(int $port, int $taskId, int $actorId, string $requestKey, float $startAt): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/http-action-worker.php', (string) $port, (string) $taskId, (string) $actorId, $requestKey, (string) $startAt],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes,
            dirname(__DIR__, 2),
        );
        if (!is_resource($process)) {
            self::fail('无法启动 HTTP 并发审批进程');
        }

        return [$process, $pipes[1]];
    }

    /** @param array{0: resource, 1: resource} $worker */
    private function readHttpWorker(array $worker): string
    {
        $output = stream_get_contents($worker[1]);
        fclose($worker[1]);
        proc_close($worker[0]);

        return trim((string) $output);
    }

    /** @return array<string, mixed> */
    private function startInstance(array $server, string $definitionId, string $key): array
    {
        $result = $this->http($server, 'POST', '/instances', [
            'definition_id' => $definitionId,
            'title' => '请假审批',
            'business_type' => 'leave',
            'business_id' => 'biz-' . $key,
            'variables' => ['days' => 2],
        ], 100, 10, 'start-' . $key);
        self::assertSame(200, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE));

        return $result['body']['data'];
    }

    private function approveFirstSeat(array $server, string $taskId, int $actorId, string $key): void
    {
        $result = $this->http($server, 'POST', '/tasks/' . $taskId . '/approvals', ['comment' => '同意'], $actorId, 10, $key);
        self::assertSame(200, $result['status'], json_encode($result['body'], JSON_UNESCAPED_UNICODE));
    }

    /** @return array{process: resource, port: int} */
    private function startHttpServer(string $driver): array
    {
        $port = $driver === 'pgsql' ? 18080 : 18081;
        $env = [
            'SAND_WORKFLOW_DB_DRIVER' => $driver,
            'SAND_WORKFLOW_NODE_ID' => $driver === 'pgsql' ? '31' : '32',
            'PHP_CLI_SERVER_WORKERS' => '4',
            'SAND_WORKFLOW_PG_HOST' => getenv('SAND_WORKFLOW_PG_HOST') ?: '127.0.0.1',
            'SAND_WORKFLOW_PG_PORT' => getenv('SAND_WORKFLOW_PG_PORT') ?: '15432',
            'SAND_WORKFLOW_PG_DB' => getenv('SAND_WORKFLOW_PG_DB') ?: 'sandwf',
            'SAND_WORKFLOW_PG_USER' => getenv('SAND_WORKFLOW_PG_USER') ?: 'postgres',
            'SAND_WORKFLOW_PG_PASSWORD' => getenv('SAND_WORKFLOW_PG_PASSWORD') ?: 'postgres',
            'SAND_WORKFLOW_MYSQL_HOST' => getenv('SAND_WORKFLOW_MYSQL_HOST') ?: '127.0.0.1',
            'SAND_WORKFLOW_MYSQL_PORT' => getenv('SAND_WORKFLOW_MYSQL_PORT') ?: '13306',
            'SAND_WORKFLOW_MYSQL_DB' => getenv('SAND_WORKFLOW_MYSQL_DB') ?: 'sandwf',
            'SAND_WORKFLOW_MYSQL_USER' => getenv('SAND_WORKFLOW_MYSQL_USER') ?: 'root',
            'SAND_WORKFLOW_MYSQL_PASSWORD' => getenv('SAND_WORKFLOW_MYSQL_PASSWORD') ?: 'root',
        ];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/http-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
            $pipes,
            dirname(__DIR__, 2),
            $env,
        );
        if (!is_resource($process)) {
            self::fail('无法启动 HTTP 测试服务');
        }
        $server = ['process' => $process, 'port' => $port];
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if (!$ready) {
            $this->stopHttpServer($server);
            self::fail('HTTP 测试服务未就绪');
        }

        return $server;
    }

    /** @param array{process: resource, port: int} $server */
    private function stopHttpServer(array $server): void
    {
        proc_terminate($server['process']);
        proc_close($server['process']);
    }

    /**
     * @param array{port: int} $server
     * @param array<string, mixed> $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function http(array $server, string $method, string $path, array $body = [], int $actorId = 100, int $orgId = 10, ?string $idempotencyKey = null): array
    {
        $url = 'http://127.0.0.1:' . $server['port'] . '/api/admin/v1/plugin/sand-workflow' . $path;
        $headers = [
            'Content-Type: application/json',
            'X-Org-Id: ' . $orgId,
            'X-Actor-Id: ' . $actorId,
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $curl = curl_init($url);
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($method !== 'GET') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        self::assertIsString($raw, $error);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded, $raw);

        return ['status' => $status, 'body' => $decoded];
    }
}
