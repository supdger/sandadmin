<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\File\Chunk;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\Chunk\ChunkUploadPolicy;
use Sandadmin\Application\File\Chunk\ChunkUploadService;
use Sandadmin\Application\File\FileSignatureValidator;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\File\UploadCompletionListener;
use Sandadmin\Domain\File\UploadSession;
use Sandadmin\Domain\File\UploadSessionState;
use Sandadmin\Domain\File\UploadSessionStore;
use Sandadmin\Domain\File\FileQuery;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Tests\Support\FakeFileRepository;
use Sandadmin\Tests\Support\FakeUploadStore;
use Sandadmin\Tests\Support\FileKit;

final class ChunkUploadServiceTest extends TestCase
{
    private const PNG_HEAD = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";

    private string $root = '';

    private FakeUploadStore $sessions;

    private FakeFileRepository $files;

    private LocalFileStorage $storage;

    protected function setUp(): void
    {
        $this->root = FileKit::scratchRoot();
        $this->sessions = new FakeUploadStore();
        $this->files = new FakeFileRepository();
        $this->storage = FileKit::storage($this->root);
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->root);
    }

    private function service(?UploadCompletionListener $completionListener = null): ChunkUploadService
    {
        return new ChunkUploadService(
            $this->storage,
            $this->sessions,
            $this->files,
            new ChunkUploadPolicy(
                maxBytes: 4096,
                minChunkBytes: 4,
                maxChunkBytes: 64,
                maxChunks: 16,
                sessionTtlSeconds: 60,
                userInflightBytes: 800,
                orgInflightBytes: 1200,
            ),
            new BoundedCopier(),
            new FinfoMimeSniffer(),
            new FileSignatureValidator(),
            $completionListener,
        );
    }

    private static function content(): string
    {
        return self::PNG_HEAD . str_repeat('a', 55);
    }

    public function testOutOfOrderChunksMergeWithSha256(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        self::assertSame(3, $session->chunkCount);

        foreach ([1, 2, 0] as $index) {
            $part = substr($content, $index * 32, 32);
            $stream = FileKit::stream($part);
            $session = $service->writeChunk(1, $session->id, 7, $index, $stream, hash('sha256', $part), $now);
            fclose($stream);
        }
        $completed = $service->complete(1, $session->id, 7, $now);

        self::assertSame(UploadSessionState::Completed, $completed->state);
        self::assertNotNull($completed->storageKey);
        self::assertNotNull($completed->fileId);
        $metadata = $this->files->findById($completed->fileId);
        self::assertNotNull($metadata);
        self::assertSame($completed->storageKey, $metadata->storageKey);
        self::assertSame(7, $metadata->uploaderId);
        self::assertMatchesRegularExpression('/\Aorg\/1\/[a-f0-9]{32}\z/', $completed->storageKey);
        $stored = $this->storage->read($completed->storageKey);
        self::assertSame($content, stream_get_contents($stored));
        fclose($stored);
        $zeroPart = substr($content, 0, 32);
        $zeroKey = 'org/1/uploads/' . $session->id . '/chunks/000000-' . substr(hash('sha256', $zeroPart), 0, 16);
        self::assertFalse($this->storage->exists($zeroKey));
    }

    public function testDuplicateChunkIsIdempotentButConflictIsRejected(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        $part = substr($content, 0, 32);
        $stream = FileKit::stream($part);
        $first = $service->writeChunk(1, $session->id, 7, 0, $stream, hash('sha256', $part), $now);
        fclose($stream);

        $again = FileKit::stream($part);
        $second = $service->writeChunk(1, $session->id, 7, 0, $again, hash('sha256', $part), $now);
        fclose($again);
        self::assertSame($first->chunks[0], $second->chunks[0]);

        $wrong = str_repeat('x', 32);
        $stream = FileKit::stream($wrong);
        try {
            $service->writeChunk(1, $session->id, 7, 0, $stream, hash('sha256', $wrong), $now);
            self::fail('同序号不同内容应拒绝');
        } catch (FileException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        } finally {
            fclose($stream);
        }
    }

    public function testRejectsOutOfRangeChunkAndCrossOrganizationSession(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        $stream = FileKit::stream(str_repeat('x', 32));
        try {
            $service->writeChunk(1, $session->id, 7, 3, $stream, null, $now);
            self::fail('越界分片应拒绝');
        } catch (FileException $error) {
            self::assertArrayHasKey('chunk_index', $error->fields);
        } finally {
            fclose($stream);
        }

        $stream = FileKit::stream(substr($content, 0, 32));
        try {
            $service->writeChunk(2, $session->id, 7, 0, $stream, null, $now);
            self::fail('跨组织会话应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_NOT_FOUND', $error->errorCode);
        } finally {
            fclose($stream);
        }

        $stream = FileKit::stream(substr($content, 0, 32));
        try {
            $service->writeChunk(1, $session->id, 8, 0, $stream, null, $now);
            self::fail('非上传人写会话应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_NOT_FOUND', $error->errorCode);
        } finally {
            fclose($stream);
        }
    }

    public function testCorruptedChunkCannotMerge(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        for ($index = 0; $index < 3; $index++) {
            $part = substr($content, $index * 32, 32);
            $stream = FileKit::stream($part);
            $service->writeChunk(1, $session->id, 7, $index, $stream, hash('sha256', $part), $now);
            fclose($stream);
        }
        $original = substr($content, 32, 32);
        $chunkKey = 'org/1/uploads/' . $session->id . '/chunks/000001-' . substr(hash('sha256', $original), 0, 16);
        $replacement = FileKit::stream(str_repeat('z', 32));
        $this->storage->put($chunkKey, $replacement, 32);
        fclose($replacement);

        try {
            $service->complete(1, $session->id, 7, $now);
            self::fail('损坏分片不能合并');
        } catch (FileException $error) {
            self::assertArrayHasKey('sha256', $error->fields);
        }
    }

    public function testExpiredSessionIsCleanedAndCannotWrite(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        $part = substr($content, 0, 32);
        $stream = FileKit::stream($part);
        $service->writeChunk(1, $session->id, 7, 0, $stream, hash('sha256', $part), $now);
        fclose($stream);

        $later = $now->modify('+61 seconds');
        self::assertSame(1, $service->sweepExpired(1, $later));
        $zeroPart = substr($content, 0, 32);
        $zeroKey = 'org/1/uploads/' . $session->id . '/chunks/000000-' . substr(hash('sha256', $zeroPart), 0, 16);
        self::assertFalse($this->storage->exists($zeroKey));
        self::assertSame(UploadSessionState::Expired, $service->session(1, $session->id, 7)->state);
    }

    public function testChunkCleanupKeepsLedgerRowAndRetriesAfterDeleteFailure(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        $part = substr($content, 0, 32);
        $stream = FileKit::stream($part);
        $service->writeChunk(1, $session->id, 7, 0, $stream, hash('sha256', $part), $now);
        fclose($stream);

        $chunkKey = 'org/1/uploads/' . $session->id . '/chunks/000000-' . substr(hash('sha256', $part), 0, 16);
        $chunkPath = $this->root . '/' . $chunkKey;
        self::assertFileExists($chunkPath);
        self::assertTrue(unlink($chunkPath));
        self::assertTrue(mkdir($chunkPath));

        $later = $now->modify('+61 seconds');
        self::assertSame(1, $service->sweepExpired(1, $later));
        self::assertDirectoryExists($chunkPath);
        self::assertNotSame([], $service->session(1, $session->id, 7)->chunks);

        self::assertTrue(rmdir($chunkPath));
        self::assertNotFalse(file_put_contents($chunkPath, $part));
        self::assertSame(1, $service->sweepExpired(1, $later));
        self::assertFileDoesNotExist($chunkPath);
        self::assertSame([], $service->session(1, $session->id, 7)->chunks);
    }

    public function testBeginRejectsForgedExecutableExtension(): void
    {
        try {
            $this->service()->begin(1, 'evil.exe', 100, 16, hash('sha256', 'x'), 7, FileVisibility::Private, new \DateTimeImmutable());
            self::fail('白名单外扩展名应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TYPE_NOT_ALLOWED', $error->errorCode);
        }
    }

    public function testInflightQuotaCountsUserAndOrganizationAcrossSessions(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $hash = hash('sha256', str_repeat('q', 500));
        $service->begin(1, 'a.png', 500, 32, $hash, 7, FileVisibility::Private, $now);

        try {
            $service->begin(1, 'b.png', 500, 32, $hash, 7, FileVisibility::Private, $now);
            self::fail('同一上传人在途总量超限应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TOO_LARGE', $error->errorCode);
        }

        $service->begin(1, 'c.png', 500, 32, $hash, 8, FileVisibility::Private, $now);
        try {
            $service->begin(1, 'd.png', 500, 32, $hash, 9, FileVisibility::Private, $now);
            self::fail('同一组织在途总量超限应拒绝');
        } catch (FileException $error) {
            self::assertSame('FILE_TOO_LARGE', $error->errorCode);
        }
    }

    public function testConditionalSaveRefusesToOverwriteTerminalState(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service();
        $hash = hash('sha256', 'x');
        $session = $service->begin(1, 'a.png', 100, 32, $hash, 7, FileVisibility::Private, $now);
        $service->abort(1, $session->id, 7, $now);

        try {
            $this->sessions->save($session, UploadSessionState::Open);
            self::fail('终态会话不能被旧快照覆盖');
        } catch (FileException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }
        self::assertSame(UploadSessionState::Aborted, $service->session(1, $session->id, 7)->state);
    }
    public function testCompletionRejectedAfterAbortReclaimsUnpublishedFile(): void
    {
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $inner = $this->sessions;
        $racingStore = new class($inner) implements UploadSessionStore {
            public function __construct(private readonly UploadSessionStore $inner)
            {
            }

            public function insert(UploadSession $session): void
            {
                $this->inner->insert($session);
            }

            public function insertWithinQuota(UploadSession $session, int $userInflightBytes, int $orgInflightBytes, \DateTimeImmutable $now): void
            {
                $this->inner->insertWithinQuota($session, $userInflightBytes, $orgInflightBytes, $now);
            }

            public function find(int $orgId, string $sessionId): ?UploadSession
            {
                return $this->inner->find($orgId, $sessionId);
            }

            public function save(UploadSession $session, ?UploadSessionState $expectedCurrent = null): void
            {
                $current = $this->inner->find($session->orgId, $session->id);
                if ($session->state === UploadSessionState::Completed && $current instanceof UploadSession && $current->state === UploadSessionState::Open) {
                    $this->inner->save($current->withState(UploadSessionState::Aborted), UploadSessionState::Open);
                }
                $this->inner->save($session, $expectedCurrent);
            }

            public function inflightBytes(int $orgId, int $uploaderId, \DateTimeImmutable $now): array
            {
                return $this->inner->inflightBytes($orgId, $uploaderId, $now);
            }

            public function expiredOpen(int $orgId, \DateTimeImmutable $now, int $limit = 100): array
            {
                return $this->inner->expiredOpen($orgId, $now, $limit);
            }

            public function terminalWithChunks(int $orgId, int $limit = 100): array
            {
                return $this->inner->terminalWithChunks($orgId, $limit);
            }

            public function removeChunk(int $orgId, string $sessionId, int $index): void
            {
                $this->inner->removeChunk($orgId, $sessionId, $index);
            }
        };
        $service = new ChunkUploadService(
            $this->storage,
            $racingStore,
            $this->files,
            new ChunkUploadPolicy(
                maxBytes: 4096,
                minChunkBytes: 4,
                maxChunkBytes: 64,
                maxChunks: 16,
                sessionTtlSeconds: 60,
                userInflightBytes: 800,
                orgInflightBytes: 1200,
            ),
            new BoundedCopier(),
            new FinfoMimeSniffer(),
            new FileSignatureValidator(),
        );
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        foreach ([0, 1, 2] as $index) {
            $part = substr($content, $index * 32, 32);
            $stream = FileKit::stream($part);
            $session = $service->writeChunk(1, $session->id, 7, $index, $stream, hash('sha256', $part), $now);
            fclose($stream);
        }

        try {
            $service->complete(1, $session->id, 7, $now);
            self::fail('合并期间会话被中止时不能完成');
        } catch (FileException $error) {
            self::assertSame('VALIDATION_FAILED', $error->errorCode);
        }

        $objectName = substr(hash('sha256', 'sand-file-object/' . $session->id . '/' . $session->sha256), 0, 32);
        $storageKey = 'org/1/' . $objectName;
        self::assertFalse($this->storage->exists($storageKey));
        self::assertNull($this->files->findByStorageKey($storageKey));
        $page = $this->files->search(new FileQuery(null, null, null, null, null, null, 1, 10));
        self::assertSame(0, $page->total);
    }

    public function testCompletionInvokesBusinessListener(): void
    {
        $listener = new class implements UploadCompletionListener {
            public ?UploadSession $completed = null;

            public function notifyCompleted(UploadSession $session): void
            {
                $this->completed = $session;
            }
        };
        $content = self::content();
        $now = new \DateTimeImmutable('2026-01-01 00:00:00+00:00');
        $service = $this->service($listener);
        $session = $service->begin(1, 'image.png', strlen($content), 32, hash('sha256', $content), 7, FileVisibility::Private, $now);
        foreach ([0, 1, 2] as $index) {
            $part = substr($content, $index * 32, 32);
            $stream = FileKit::stream($part);
            $session = $service->writeChunk(1, $session->id, 7, $index, $stream, hash('sha256', $part), $now);
            fclose($stream);
        }

        $completed = $service->complete(1, $session->id, 7, $now);

        self::assertNotNull($listener->completed);
        self::assertSame($completed->id, $listener->completed->id);
        self::assertSame(7, $listener->completed->uploaderId);
        self::assertSame(UploadSessionState::Completed, $listener->completed->state);
    }

}
