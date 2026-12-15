<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Application\File;

use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Domain\File\ObjectKey;
use Sandadmin\Infra\File\TemporaryUrlSigner;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/**
 * 真实 webman HTTP 验收：登录 Cookie 初始化分片上传、逐片 PUT、完成合并、
 * 再按签名 URL 下载回原文。需要 SAND_TEST_DB_URL 指向已迁移测试库。
 */
#[Group('integration')]
final class ChunkHttpFlowTest extends PgFileCase
{
    private const PORT = 19184;

    private const HOST = '127.0.0.1';

    private static bool $started = false;

    private static string $token = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (!self::$available) {
            return;
        }
        self::$token = bin2hex(random_bytes(32));
        $dialect = SqlDialect::fromPdo(self::pdo());
        self::pdo()->prepare(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (?, ?, \'password\', \'127.0.0.1\', CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(1, 'hour') . ')',
        )->execute([self::$userId, hash('sha256', self::$token)]);
        self::startWebman();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$started) {
            self::stopWebman();
        }
        if (self::$available && self::$token !== '') {
            self::pdo()->prepare('DELETE FROM sand_system_session WHERE token_hash = ?')
                ->execute([hash('sha256', self::$token)]);
        }
        parent::tearDownAfterClass();
    }

    public function testRealHttpChunkUploadMergeAndSignedDownload(): void
    {
        $client = new Client([
            'base_uri' => 'http://' . self::HOST . ':' . self::PORT,
            'http_errors' => false,
            'timeout' => 10,
        ]);
        $headers = [
            'Cookie' => SessionCookie::NAME . '=' . self::$token,
            'X-Requested-With' => 'XMLHttpRequest',
        ];
        foreach ([[], ['Cookie' => SessionCookie::NAME . '=bogus']] as $badHeaders) {
            $rejected = $client->post('/api/admin/v1/file-upload-sessions', [
                'headers' => $badHeaders + ['Content-Type' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'],
                'body' => '{}',
            ]);
            self::assertSame(401, $rejected->getStatusCode(), (string) $rejected->getBody());
        }

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $content = $png . str_repeat('a', 1048576 + 33 - strlen($png));
        $chunkSize = 1048576;
        $begin = $client->post('/api/admin/v1/file-upload-sessions', [
            'headers' => $headers + ['Content-Type' => 'application/json'],
            'body' => (string) json_encode([
                'original_name' => 'flow.png',
                'size_bytes' => strlen($content),
                'chunk_size' => $chunkSize,
                'sha256' => hash('sha256', $content),
                'visibility' => 'private',
            ], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(200, $begin->getStatusCode(), (string) $begin->getBody());
        $beginPayload = self::data((string) $begin->getBody());
        $sessionId = $beginPayload['upload_session_id'] ?? null;
        self::assertIsString($sessionId);
        self::assertSame([0, 1], $beginPayload['missing_indexes']);

        foreach ([0, 1] as $index) {
            $part = substr($content, $index * $chunkSize, $chunkSize);
            $written = $client->put('/api/admin/v1/file-upload-sessions/' . $sessionId . '/chunks/' . $index, [
                'headers' => $headers + [
                    'Content-Type' => 'application/octet-stream',
                    'X-Chunk-Sha256' => hash('sha256', $part),
                ],
                'body' => $part,
            ]);
            self::assertSame(200, $written->getStatusCode(), (string) $written->getBody());
        }

        $complete = $client->post('/api/admin/v1/file-upload-sessions/' . $sessionId . '/complete', [
            'headers' => $headers,
        ]);
        self::assertSame(200, $complete->getStatusCode(), (string) $complete->getBody());
        $completePayload = self::data((string) $complete->getBody());
        self::assertSame('completed', $completePayload['state']);
        $fileId = $completePayload['file_id'] ?? null;
        self::assertTrue(is_string($fileId) || is_int($fileId));

        $temporary = $client->post('/api/admin/v1/files/' . $fileId . '/temporary-url', [
            'headers' => $headers,
        ]);
        self::assertSame(200, $temporary->getStatusCode(), (string) $temporary->getBody());
        $temporaryPayload = self::data((string) $temporary->getBody());
        $url = $temporaryPayload['url'] ?? null;
        self::assertIsString($url);

        $download = $client->get($url);
        self::assertSame(200, $download->getStatusCode(), (string) $download->getBody());
        self::assertSame($content, (string) $download->getBody());

        $path = parse_url($url, PHP_URL_PATH);
        self::assertIsString($path);
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $signedKey = $query['key'] ?? null;
        self::assertIsString($signedKey);

        $tampered = $query;
        $tampered['key'] = 'org/1/' . str_repeat('b', 32);
        $rejected = $client->get($path . '?' . http_build_query($tampered));
        self::assertSame(403, $rejected->getStatusCode(), '篡改对象键应拒绝');

        $signer = new TemporaryUrlSigner(str_repeat('http-flow-secret-', 3));
        $expiredQuery = $signer->signQuery(
            ObjectKey::parse($signedKey),
            new \DateTimeImmutable('-1 seconds', new \DateTimeZone('UTC')),
        );
        $expired = $client->get($path . '?' . $expiredQuery);
        self::assertSame(403, $expired->getStatusCode(), '过期签名应拒绝');

        $crossOrg = $client->get($url, ['headers' => ['X-Org-Id' => '2']]);
        self::assertSame(403, $crossOrg->getStatusCode(), '组织不匹配应拒绝');

        self::pdo()->prepare('UPDATE sand_system_file SET delete_time = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([(int) $fileId]);
        $deleted = $client->get($url);
        self::assertSame(404, $deleted->getStatusCode(), '软删文件应拒绝');
        self::pdo()->prepare('UPDATE sand_system_file SET delete_time = NULL WHERE id = ?')
            ->execute([(int) $fileId]);

        $noticeQuery = self::pdo()->prepare(
            'SELECT text, link FROM sand_system_notification'
            . ' WHERE user_id = ? AND source_code = ? ORDER BY id DESC LIMIT 1',
        );
        $noticeQuery->execute([self::$userId, 'file.upload_completed']);
        $notice = $noticeQuery->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($notice);
        self::assertSame('文件 flow.png 上传完成', $notice['text'] ?? null);
        self::assertSame('/data/file', $notice['link'] ?? null);
        self::pdo()->prepare('DELETE FROM sand_system_notification WHERE user_id = ? AND source_code = ?')
            ->execute([self::$userId, 'file.upload_completed']);
    }


    public function testRealHttpBatchNotificationReadUsesSessionIdentity(): void
    {
        $client = new Client([
            'base_uri' => 'http://' . self::HOST . ':' . self::PORT,
            'http_errors' => false,
            'timeout' => 10,
        ]);
        $source = 'test.http_batch_' . bin2hex(random_bytes(4));
        $dialect = SqlDialect::fromPdo(self::pdo());
        $ids = [];
        foreach ([self::$userId, self::$userId, self::$otherUserId] as $index => $userId) {
            $row = $dialect->pdoInsertAndReturn(
                self::pdo(),
                'INSERT INTO sand_system_notification (user_id, source_code, text) VALUES (:user_id, :source, :text)',
                ['user_id' => $userId, 'source' => $source, 'text' => 'HTTP 批量已读' . $index],
                'sand_system_notification',
                ['id'],
            );
            $ids[] = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        }
        [$first, $second, $foreign] = $ids;
        $headers = [
            'Cookie' => SessionCookie::NAME . '=' . self::$token,
            'X-Requested-With' => 'XMLHttpRequest',
            'Content-Type' => 'application/json',
        ];
        foreach ([[], ['Cookie' => SessionCookie::NAME . '=bogus']] as $badHeaders) {
            $rejected = $client->post('/api/admin/v1/notifications/read', [
                'headers' => $badHeaders + ['X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/json'],
                'body' => (string) json_encode(['notification_ids' => [$first]], JSON_THROW_ON_ERROR),
            ]);
            self::assertSame(401, $rejected->getStatusCode(), (string) $rejected->getBody());
        }

        $crossUser = $client->post('/api/admin/v1/notifications/read', [
            'headers' => $headers,
            'body' => (string) json_encode(['notification_ids' => [$first, $foreign]], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(404, $crossUser->getStatusCode(), (string) $crossUser->getBody());
        self::assertNull(self::notificationReadTime($first));
        self::assertNull(self::notificationReadTime($foreign));

        $accepted = $client->post('/api/admin/v1/notifications/read', [
            'headers' => $headers,
            'body' => (string) json_encode(['notification_ids' => [$first, $second]], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(200, $accepted->getStatusCode(), (string) $accepted->getBody());
        $payload = self::data((string) $accepted->getBody());
        self::assertSame(2, $payload['marked'] ?? null);
        self::assertNotNull(self::notificationReadTime($first));
        self::assertNotNull(self::notificationReadTime($second));
        self::assertNull(self::notificationReadTime($foreign));
        self::pdo()->prepare('DELETE FROM sand_system_notification WHERE source_code = ?')->execute([$source]);
    }

    private static function notificationReadTime(int $id): mixed
    {
        $statement = self::pdo()->prepare('SELECT read_time FROM sand_system_notification WHERE id = ?');
        if (!$statement instanceof \PDOStatement) {
            throw new \RuntimeException('通知读取时间查询预处理失败');
        }
        $statement->execute([$id]);

        return $statement->fetchColumn();
    }

    /** @return array<string, mixed> */
    private static function data(string $body): array
    {
        $decoded = json_decode($body, true);
        $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private static function startWebman(): void
    {
        $serverRoot = dirname(__DIR__, 4);
        if (!is_dir($serverRoot . '/runtime')) {
            mkdir($serverRoot . '/runtime', 0777, true);
        }
        self::stopWebman();
        $environment = self::processEnvironment();
        $command = [PHP_BINARY, 'start.php', 'start', '-d'];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $serverRoot . '/runtime/test-webman-start.log', 'a'], 2 => STDERR],
            $pipes,
            $serverRoot,
            $environment,
        );
        if (!is_resource($process)) {
            self::fail('webman 测试进程无法启动');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        $exit = proc_close($process);
        self::assertSame(0, $exit, 'webman 启动命令失败');
        for ($attempt = 0; $attempt < 80; $attempt++) {
            $socket = @fsockopen(self::HOST, self::PORT, $errorNumber, $errorText, 0.2);
            if (is_resource($socket)) {
                fclose($socket);
                self::$started = true;

                return;
            }
            usleep(250000);
        }
        self::stopWebman();
        self::fail('webman 测试服务未在端口就绪');
    }

    private static function stopWebman(): void
    {
        $serverRoot = dirname(__DIR__, 4);
        $command = [PHP_BINARY, 'start.php', 'stop'];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['file', $serverRoot . '/runtime/test-webman-stop.log', 'a'], 2 => STDERR],
            $pipes,
            $serverRoot,
            self::processEnvironment(),
        );
        if (is_resource($process)) {
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            proc_close($process);
        }
        self::$started = false;
    }

    /** @return array<string, string> */
    private static function processEnvironment(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $database = DatabaseConfig::normalize(['url' => $url]);
        $environment = [];
        foreach (getenv() as $key => $value) {
            $environment[$key] = $value;
        }
        $environment['DB_TYPE'] = $database['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $environment['DB_HOST'] = $database['host'];
        $environment['DB_PORT'] = (string) $database['port'];
        $environment['DB_NAME'] = $database['dbname'];
        $environment['DB_USER'] = $database['user'];
        $environment['DB_PASSWORD'] = $database['password'];
        $environment['SANDADMIN_SERVER_LISTEN'] = 'http://' . self::HOST . ':' . self::PORT;
        $environment['SANDADMIN_WEB_WORKERS'] = '1';
        $environment['SANDADMIN_TASK_WORKERS'] = '1';
        $environment['SAND_FILE_URL_SECRET'] = str_repeat('http-flow-secret-', 3);
        $environment['SAND_TEST_INTEGRATION_IDGEN'] = '1';
        $environment['SAND_IDGEN_NODE_RANGE'] = '0-1023';
        $environment['SAND_IDGEN_NODE_ID'] = '0';
        $environment['SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS'] = '10';

        return $environment;
    }
}
