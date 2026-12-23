<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Plugin\PluginStateWriter;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Infra\Stream\StreamProfile;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\PluginStreamController;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Stream\MemoryStreamMetrics;
use Sandadmin\Tests\Support\DefaultAssembly;
use Sandadmin\Tests\Support\ManualTicker;
use support\Request;
use support\Response;
use Workerman\Connection\TcpConnection;
use Workerman\Events\Select;

/** 正式插件 SSE 入口：真实会话 Cookie、真实库权威状态、存量升级首次发布与停用断流。 */
final class PluginStreamHttpTest extends TestCase
{
    private const PLUGIN = 'sand-stream-http';

    private const PHONE = '13900000077';

    private const DEPT = '插件流测试部';

    public function testFormalEntryStreamsForTrustedSessionAndStopsOnDisable(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已应用迁移的 PostgreSQL 或 MySQL');
        }
        $registry = DefaultAssembly::registry($url);
        $connection = $registry->host();
        $handler = static function (mixed $identity, mixed $registry, array $payload): array {
            $cursor = is_string($payload['cursor'] ?? null) ? $payload['cursor'] : '';

            return ['events' => [['id' => $cursor . 'x', 'event' => 'tick', 'data' => 'ok']]];
        };
        $catalog = new PluginExecutionCatalog([], [], [], [
            'sand_stream.tail' => ['plugin' => self::PLUGIN, 'permission' => 'authenticated', 'handler' => $handler],
            'sand_stream.admin' => ['plugin' => self::PLUGIN, 'permission' => 'system:audit:global-read', 'handler' => $handler],
            'sand_stream.internal' => ['plugin' => self::PLUGIN, 'handler' => $handler],
        ]);
        $writer = new PluginStateWriter($connection);
        $previous = $writer->currentAssemblyRelease();
        $this->cleanup($connection);
        try {
            $connection->executeStatement(
                'INSERT INTO sand_system_dept (name, status) VALUES (?, 1)',
                [self::DEPT],
            );
            $connection->executeStatement(
                'INSERT INTO sand_system_user (phone, nickname, password_hash, dept_id, status, must_change_password)'
                . " SELECT ?, 'stream user', 'test-hash', id, 1, FALSE FROM sand_system_dept WHERE name = ?",
                [self::PHONE, self::DEPT],
            );
            $userId = $connection->fetchOne('SELECT id FROM sand_system_user WHERE phone = ?', [self::PHONE]);
            $token = bin2hex(random_bytes(32));
            $connection->executeStatement(
                'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
                . " VALUES (?, ?, 'password', '127.0.0.1', CURRENT_TIMESTAMP + "
                . SqlDialect::fromConnection($connection)->intervalExpression(1, 'hour') . ')',
                [$userId, hash('sha256', $token)],
            );
            $connection->executeStatement(
                'INSERT INTO sand_system_plugin (code, name, version, host_constraint, manifest_sha256, state)'
                . " VALUES (?, 'stream', '1.0.0', '^1.0', ?, 'enabled')",
                [self::PLUGIN, str_repeat('a', 64)],
            );
            $connection->executeStatement("UPDATE sand_system_plugin_runtime_state SET assembly_release_id = '' WHERE id = 1");

            $ticker = new ManualTicker();
            $supervisor = new StreamSupervisor(StreamProfile::fromArray('web', []), $ticker, new MemoryStreamMetrics());
            $controller = new PluginStreamController(
                static fn (): BizKernel => BizKernel::fromRegistry($registry, null, $catalog),
                $supervisor,
                $ticker,
            );

            [$response] = $this->open($controller, $token, 'sand_stream.tail');
            self::assertSame(403, $response->getStatusCode(), '活动代次仍是迁移初值时必须拒绝开流');
            self::assertStringContainsString('PLUGIN_DISABLED', $response->rawBody());
            self::assertTrue($writer->initializeAssemblyRelease($catalog->releaseId()));
            self::assertFalse($writer->initializeAssemblyRelease('another-release'));

            self::assertSame(401, $this->open($controller, str_repeat('0', 64), 'sand_stream.tail')[0]->getStatusCode());
            self::assertSame(403, $this->open($controller, $token, 'sand_stream.admin')[0]->getStatusCode());
            self::assertSame(404, $this->open($controller, $token, 'sand_stream.internal')[0]->getStatusCode());
            self::assertSame(0, $supervisor->activeCount());

            [$response, $peer] = $this->open($controller, $token, 'sand_stream.tail');
            self::assertSame(200, $response->getStatusCode(), $response->rawBody());
            self::assertSame('text/event-stream', $response->getHeader('Content-Type'));
            $ticker->advance(1.5);
            $output = (string) stream_get_contents($peer);
            self::assertStringContainsString('event: tick', $output);
            self::assertStringContainsString('id: xx', $output, '游标必须逐拍前进');

            $connection->executeStatement("UPDATE sand_system_plugin SET state = 'disabled' WHERE code = ?", [self::PLUGIN]);
            $writer->advanceState(self::PLUGIN, $catalog->releaseId());
            $ticker->advance(1.0);
            self::assertStringContainsString('PLUGIN_DISABLED', (string) stream_get_contents($peer));
            self::assertSame(0, $supervisor->activeCount());
        } finally {
            $this->cleanup($connection);
            $connection->executeStatement(
                'UPDATE sand_system_plugin_runtime_state SET assembly_release_id = ? WHERE id = 1',
                [$previous],
            );
        }
    }

    /** @return array{0: Response, 1: resource} */
    private function open(PluginStreamController $controller, string $token, string $streamKey): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        stream_set_blocking($pair[1], false);
        $request = new Request(
            'GET /api/admin/v1/plugins/' . self::PLUGIN . '/streams/' . $streamKey . " HTTP/1.1\r\nHost: example.test\r\n"
            . 'Cookie: ' . SessionCookie::NAME . '=' . $token . "\r\n\r\n"
        );
        $request->connection = new TcpConnection(new Select(), $pair[0]);
        (new RequestContextStore())->clear();
        try {
            return [$controller->open($request, self::PLUGIN, $streamKey), $pair[1]];
        } finally {
            (new RequestContextStore())->clear();
        }
    }

    private function cleanup(\Doctrine\DBAL\Connection $connection): void
    {
        $connection->executeStatement(
            'DELETE FROM sand_system_session WHERE user_id IN (SELECT id FROM sand_system_user WHERE phone = ?)',
            [self::PHONE],
        );
        $connection->executeStatement('DELETE FROM sand_system_user WHERE phone = ?', [self::PHONE]);
        $connection->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [self::PLUGIN]);
        $connection->executeStatement('DELETE FROM sand_system_dept WHERE name = ?', [self::DEPT]);
    }
}
