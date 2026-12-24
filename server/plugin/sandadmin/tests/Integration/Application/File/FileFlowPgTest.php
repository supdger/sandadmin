<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Application\File;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\FileHttp;
use Sandadmin\Application\File\FileService;
use Sandadmin\Application\File\IdempotentReplay;
use Sandadmin\Application\File\PrincipalFileActorProvider;
use Sandadmin\Application\File\StorageConfig;
use Sandadmin\Application\File\UploadService;
use Sandadmin\Domain\File\FileActor;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\FileKind;
use Sandadmin\Domain\File\FileUsage;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoCleanupQueue;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Http\PrincipalFactory;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SessionPrincipalProvider;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Infra\Idempotency\PdoIdempotencyStore;
use Sandadmin\Task\Handler\FileCleanupTaskHandler;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\PrincipalTaskActorProvider;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskState;
use Sandadmin\Tests\Integration\Support\PgFileCase;
use Sandadmin\Tests\Support\FileKit;
use support\Request;

/**
 * 上传→元数据→幂等→下载鉴权的端到端验证（pgsql 与 mysql 双库通用，
 * 文件名保留 Pg 后缀只因历史命名，见 PgFileCase 方言说明）。
 * 需要 SAND_TEST_DB_URL；存储对象落临时目录。
 */
#[Group('integration')]
final class FileFlowPgTest extends PgFileCase
{
    private string $root = '';

    private LocalFileStorage $storage;

    private PdoFileRepository $repository;

    private PdoIdempotencyStore $idempotency;

    protected function setUp(): void
    {
        parent::setUp();
        (new RequestContextStore())->clear();
        $this->root = FileKit::scratchRoot();
        $this->storage = FileKit::storage($this->root);
        $this->repository = new PdoFileRepository(self::pdo());
        $this->idempotency = new PdoIdempotencyStore(self::pdo());
    }

    protected function tearDown(): void
    {
        (new RequestContextStore())->clear();
        FileKit::removeTree($this->root);
    }

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";

    private function uploads(): UploadService
    {
        return new UploadService(
            $this->storage,
            $this->repository,
            FileKit::config(),
            new FinfoMimeSniffer(),
            new BoundedCopier(),
            $this->idempotency,
        );
    }

    private function service(): FileService
    {
        return new FileService($this->repository, $this->storage, new PdoCleanupQueue(self::pdo()), $this->idempotency);
    }

    private function database(): ProcessDatabase
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $database = new ProcessDatabase(['url' => $url, 'connect_timeout' => 2]);
        $database->beginUse();

        return $database;
    }

    public function testSessionCookieResolvesActorAndAuthenticatedUploadSucceeds(): void
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $insert = self::pdo()->prepare(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (:user_id, :token_hash, :auth_method, :ip, :expire_time)'
        );
        $insert->execute([
            'user_id' => self::$userId,
            'token_hash' => $hash,
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => date('Y-m-d H:i:s', time() + 3600),
        ]);
        $database = $this->database();
        try {
            $request = new Request(
                "POST /api/admin/v1/files HTTP/1.1\r\nHost: example.test\r\nCookie: "
                . SessionCookie::NAME . '=' . $token . "\r\n\r\n"
            );
            $provider = new PrincipalFileActorProvider(new SessionPrincipalProvider($database->dbal()));
            $actor = $provider->actor($request);
            self::assertNotNull($actor);
            self::assertSame(self::$userId, $actor->userId);
            self::assertSame((string) self::$userId, (new RequestContextStore())->get()?->user?->id);
            $taskActor = (new PrincipalTaskActorProvider(new SessionPrincipalProvider($database->dbal())))->actor($request);
            self::assertNotNull($taskActor);
            self::assertSame(self::$userId, $taskActor->userId);

            $stream = FileKit::stream(self::PNG . 'session');
            $outcome = FileHttp::upload($this->uploads(), $actor, $stream, null, 'floor-plan.png', 'private', null, null, 'req-session-upload');
            fclose($stream);

            self::assertSame(200, $outcome['status']);
            $data = $outcome['body']['data'] ?? null;
            self::assertIsArray($data);
            self::assertSame((string) self::$userId, $data['uploader_id'] ?? null);
            self::assertSame('image/png', $data['media_type'] ?? null);
            $fileId = $data['id'] ?? null;
            if (!is_string($fileId) || preg_match('/^\d+$/', $fileId) !== 1) {
                self::fail('上传响应缺少合法文件 id');
            }
            $record = $this->repository->findById((int) $fileId);
            self::assertNotNull($record);
            self::assertTrue($this->storage->exists($record->storageKey));
        } finally {
            self::pdo()->prepare('DELETE FROM sand_system_session WHERE token_hash = :token_hash')->execute(['token_hash' => $hash]);
            $database->close();
        }
    }

    public function testMissingSessionKeepsUploadFailClosed(): void
    {
        $database = $this->database();
        try {
            $request = new Request("POST /api/admin/v1/files HTTP/1.1\r\nHost: example.test\r\n\r\n");
            $provider = new PrincipalFileActorProvider(new SessionPrincipalProvider($database->dbal()));
            self::assertNull($provider->actor($request));

            $stream = FileKit::stream(self::PNG . 'anonymous');
            $outcome = FileHttp::upload($this->uploads(), null, $stream, null, 'floor-plan.png', 'private', null, null, 'req-anonymous-upload');
            fclose($stream);

            self::assertSame(401, $outcome['status']);
            self::assertSame('UNAUTHENTICATED', $outcome['body']['code'] ?? null);
        } finally {
            $database->close();
        }
    }

    public function testIdleSessionDoesNotResolveActor(): void
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        self::pdo()->prepare(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (:user_id, :token_hash, :auth_method, :ip, :expire_time)'
        )->execute([
            'user_id' => self::$userId,
            'token_hash' => $hash,
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'expire_time' => date('Y-m-d H:i:s', time() + 6 * 3600),
        ]);
        $dialect = SqlDialect::fromPdo(self::pdo());
        self::pdo()->prepare(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(3, 'hours')
            . ' WHERE token_hash = :token_hash'
        )->execute(['token_hash' => $hash]);
        $database = $this->database();
        try {
            $request = new Request(
                "POST /api/admin/v1/files HTTP/1.1\r\nHost: example.test\r\nCookie: "
                . SessionCookie::NAME . '=' . $token . "\r\n\r\n"
            );
            $provider = new PrincipalFileActorProvider(new SessionPrincipalProvider($database->dbal()));

            self::assertNull($provider->actor($request));
        } finally {
            self::pdo()->prepare('DELETE FROM sand_system_session WHERE token_hash = :token_hash')->execute(['token_hash' => $hash]);
            $database->close();
        }
    }

    public function testLoopbackDevBearerResolvesActorAndUploadSucceeds(): void
    {
        $old = getenv('SAND_DEV_LOGIN');
        putenv('SAND_DEV_LOGIN=1');
        $database = $this->database();
        try {
            $request = new class("POST /api/admin/v1/files HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer dev-upload-token\r\n\r\n") extends Request {
                public function getRemoteIp(): string
                {
                    return '127.0.0.1';
                }
            };
            $provider = new PrincipalFileActorProvider(PrincipalFactory::create($database->dbal()));
            $actor = $provider->actor($request);
            self::assertNotNull($actor);
            self::assertTrue($actor->can('*'));

            $stream = FileKit::stream(self::PNG . 'dev-token');
            $outcome = FileHttp::upload($this->uploads(), $actor, $stream, null, 'floor-plan.png', 'private', null, null, 'req-dev-upload');
            fclose($stream);

            self::assertSame(200, $outcome['status']);
        } finally {
            if ($old === false) {
                putenv('SAND_DEV_LOGIN');
            } else {
                putenv('SAND_DEV_LOGIN=' . $old);
            }
            $database->close();
        }
    }

    public function testUploadPersistsMetadataUsageAndIdempotency(): void
    {
        $stream = FileKit::stream(self::PNG . 'flow');
        $record = $this->uploads()->upload(
            $stream, null, '流程图.png', FileVisibility::Public, null, self::$userId, 'flow-key'
        );
        fclose($stream);

        self::assertSame(FileKind::Image, $record->kind);
        self::assertTrue($this->storage->exists($record->storageKey));

        // 落库行可被仓储读回，usage_state=unknown（未登记用途）
        $found = $this->repository->findById($record->id);
        self::assertNotNull($found);
        self::assertSame('unknown', $found->usageState->value);
        self::assertSame(self::$userId, $found->uploaderId);

        // 同键同内容重放：返回首次 FileObject，不产生第二条记录
        $replay = FileKit::stream(self::PNG . 'flow');
        try {
            $this->uploads()->upload($replay, null, '流程图.png', FileVisibility::Public, null, self::$userId, 'flow-key');
            self::fail('应抛 IdempotentReplay');
        } catch (IdempotentReplay $signal) {
            // json 列往返后 response 为对象且不保序，按解码后内容比较
            $encoded = json_encode($signal->response);
            self::assertIsString($encoded);
            self::assertEquals($record->toApi(), json_decode($encoded, true));
        } finally {
            fclose($replay);
        }
        self::assertSame(1, $this->repository->search(new \Sandadmin\Domain\File\FileQuery(
            keyword: null, kind: null, usageState: null, uploaderId: null,
            createTimeFrom: null, createTimeTo: null, page: 1, pageSize: 20,
        ))->total);

        // 同键不同内容 → 409
        $other = FileKit::stream(self::PNG . 'different');
        try {
            $this->uploads()->upload($other, null, '流程图.png', FileVisibility::Public, null, self::$userId, 'flow-key');
            self::fail('应报幂等冲突');
        } catch (FileException $error) {
            self::assertSame('IDEMPOTENCY_KEY_REUSED', $error->errorCode);
        } finally {
            fclose($other);
        }
    }

    public function testUploadWithUsageRegistersFileUsageRow(): void
    {
        $usage = \Sandadmin\Domain\File\UsageDraft::parse('announcement:7');
        $stream = FileKit::stream(self::PNG);
        $record = $this->uploads()->upload(
            $stream, null, 'a.png', FileVisibility::Private, $usage, self::$userId
        );
        fclose($stream);

        $usages = $this->repository->usagesFor($record->id);
        self::assertCount(1, $usages);
        self::assertSame('announcement', $usages[0]->subjectType);
        self::assertSame('7', $usages[0]->subjectId);
        $found = $this->repository->findById($record->id);
        self::assertNotNull($found);
        self::assertSame('used', $found->usageState->value);
    }

    public function testDownloadAuthzAndDeleteFlow(): void
    {
        $service = $this->service();
        $access = new \Sandadmin\Tests\Support\FakeUsageAccess();

        // public 文件：任意登录用户可下
        $pub = FileKit::stream(self::PNG);
        $public = $this->uploads()->upload($pub, null, 'pub.png', FileVisibility::Public, null, self::$userId);
        fclose($pub);
        $record = $service->findForManagement($public->id);
        $service->assertDownloadable($record, new FileActor(self::$otherUserId, []), $access);
        $path = $service->downloadPath($record);
        self::assertFileExists($path);

        // private 文件：非上传人无 file:index → 403；上传人 → 通过
        $priv = FileKit::stream(self::PNG);
        $private = $this->uploads()->upload($priv, null, 'priv.png', FileVisibility::Private, null, self::$userId);
        fclose($priv);
        $record = $service->findForManagement($private->id);
        try {
            $service->assertDownloadable($record, new FileActor(self::$otherUserId, []), $access);
            self::fail('private 文件应拒绝非上传人');
        } catch (FileException $error) {
            self::assertSame('PERMISSION_DENIED', $error->errorCode);
        }
        $service->assertDownloadable($record, new FileActor(self::$userId, []), $access);

        // 删除：软删墓碑 + 对象清除 + 幂等重放
        $service->remove($private->id, self::$userId, 'pg-del-1');
        self::assertNull($this->repository->findById($private->id));
        try {
            $service->remove($private->id, self::$userId, 'pg-del-1');
            self::fail('应重放首次删除结果');
        } catch (IdempotentReplay) {
        }
    }

    public function testCleanupTaskRunsAndDeletesUnusedOldFiles(): void
    {
        $usage = new \Sandadmin\Domain\File\UsageDraft('announcement', 'old-unused', '旧公告附件');
        $stream = FileKit::stream(self::PNG);
        $old = $this->uploads()->upload($stream, null, 'old-unused.png', FileVisibility::Private, $usage, self::$userId);
        fclose($stream);
        $this->repository->removeUsage(new FileUsage($old->id, 'announcement', 'old-unused', '旧公告附件'));
        $aged = self::pdo()->prepare("UPDATE sand_system_file SET create_time = '2000-01-01 00:00:00' WHERE id = :id");
        $aged->execute(['id' => $old->id]);

        $recentStream = FileKit::stream(self::PNG);
        $recent = $this->uploads()->upload($recentStream, null, 'recent-unused.png', FileVisibility::Private, $usage, self::$userId);
        fclose($recentStream);
        $this->repository->removeUsage(new FileUsage($recent->id, 'announcement', 'old-unused', '旧公告附件'));

        $accepted = $this->service()->cleanup(self::$userId, 'pg-clean-run-1');
        $handler = new FileCleanupTaskHandler(
            static fn (): \PDO => self::pdo(),
            fn (): LocalFileStorage => $this->storage,
        );
        $factory = new MappedTaskHandlerFactory(['cleanup.files' => $handler]);
        $store = new PdoTaskStore(self::pdo(), [], $factory->hostTypes());
        $executor = new TaskExecutor(
            $store,
            $factory,
            new SystemClock(),
            'file-cleanup-test-worker',
            TaskConfig::fromArray([]),
        );

        $done = $executor->tick();
        self::assertNotNull($done);
        self::assertSame($accepted['task_id'], $done->publicId);
        self::assertSame(TaskState::Succeeded, $done->state, (string) $done->errorMessage);
        self::assertSame(1, $done->result['deleted_count'] ?? null);
        self::assertSame($old->sizeBytes, $done->result['freed_bytes'] ?? null);
        self::assertNull($this->repository->findById($old->id));
        self::assertFalse($this->storage->exists($old->storageKey));
        self::assertNotNull($this->repository->findById($recent->id));
        self::assertTrue($this->storage->exists($recent->storageKey));
    }

    public function testCleanupScanPassesMissingTombstonesAndReachesLaterUnusedFiles(): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        self::pdo()->beginTransaction();
        try {
            $insert = self::pdo()->prepare(
                'INSERT INTO sand_system_file ('
                . 'original_name, kind, media_type, extension, size_bytes, sha256, storage_key,'
                . ' visibility, purpose, usage_tracked, uploader_id, create_time, update_time, delete_time'
                . ') VALUES ('
                . ':original_name, :kind, :media_type, :extension, :size_bytes, :sha256, :storage_key,'
                . ' :visibility, :purpose, :usage_tracked, :uploader_id, :create_time, :update_time, :delete_time'
                . ')'
            );
            for ($index = 1; $index <= 501; $index++) {
                $suffix = dechex($index);
                $insert->execute([
                    'original_name' => 'missing-' . $index . '.png',
                    'kind' => 'image',
                    'media_type' => 'image/png',
                    'extension' => 'png',
                    'size_bytes' => 1,
                    'sha256' => str_pad($suffix, 64, '0', STR_PAD_LEFT),
                    'storage_key' => str_pad($suffix, 32, '0', STR_PAD_LEFT),
                    'visibility' => 'private',
                    'purpose' => 'attachment',
                    'usage_tracked' => $dialect->booleanValue(true),
                    'uploader_id' => self::$userId,
                    'create_time' => '2000-01-01 00:00:00',
                    'update_time' => '2000-01-01 00:00:00',
                    'delete_time' => '2000-01-01 00:00:00',
                ]);
            }
            self::pdo()->commit();
        } catch (\Throwable $error) {
            if (self::pdo()->inTransaction()) {
                self::pdo()->rollBack();
            }
            throw $error;
        }

        $usage = new \Sandadmin\Domain\File\UsageDraft('announcement', 'after-tombstones', '后续旧附件');
        $activeStream = FileKit::stream(self::PNG);
        $active = $this->uploads()->upload($activeStream, null, 'after-tombstones.png', FileVisibility::Private, $usage, self::$userId);
        fclose($activeStream);
        $this->repository->removeUsage(new FileUsage($active->id, 'announcement', 'after-tombstones', '后续旧附件'));
        self::pdo()->prepare("UPDATE sand_system_file SET create_time = '2000-01-01 00:00:00' WHERE id = :id")
            ->execute(['id' => $active->id]);

        $accepted = $this->service()->cleanup(self::$userId, 'pg-clean-past-tombstones');
        $handler = new FileCleanupTaskHandler(
            static fn (): \PDO => self::pdo(),
            fn (): LocalFileStorage => $this->storage,
        );
        $factory = new MappedTaskHandlerFactory(['cleanup.files' => $handler]);
        $store = new PdoTaskStore(self::pdo(), [], $factory->hostTypes());
        $executor = new TaskExecutor(
            $store,
            $factory,
            new SystemClock(),
            'file-cleanup-cursor-worker',
            TaskConfig::fromArray([]),
        );

        $done = $executor->tick();
        self::assertNotNull($done);
        self::assertSame($accepted['task_id'], $done->publicId);
        self::assertSame(TaskState::Succeeded, $done->state, (string) $done->errorMessage);
        self::assertSame(502, $done->result['scanned_count'] ?? null);
        self::assertSame(1, $done->result['deleted_count'] ?? null);
        self::assertFalse($this->storage->exists($active->storageKey));
        self::assertNull($this->repository->findById($active->id));
    }

    public function testCleanupEnqueuesTaskRunRow(): void
    {
        $service = $this->service();
        $accepted = $service->cleanup(self::$userId, 'pg-clean-1');
        self::assertSame('queued', $accepted['state']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $accepted['task_id']);

        // 同键重放返回同一任务
        $again = $service->cleanup(self::$userId, 'pg-clean-1');
        self::assertSame($accepted['task_id'], $again['task_id']);
    }
}
