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
use Sandadmin\Domain\File\UploadSessionState;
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

    private function service(): ChunkUploadService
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
            ),
            new BoundedCopier(),
            new FinfoMimeSniffer(),
            new FileSignatureValidator(),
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
        self::assertMatchesRegularExpression('/\A1\/[a-f0-9]{32}\z/', $completed->storageKey);
        $stored = $this->storage->read($completed->storageKey);
        self::assertSame($content, stream_get_contents($stored));
        fclose($stored);
        $zeroPart = substr($content, 0, 32);
        $zeroKey = '1/uploads/' . $session->id . '/chunks/000000-' . substr(hash('sha256', $zeroPart), 0, 16);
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
        $chunkKey = '1/uploads/' . $session->id . '/chunks/000001-' . substr(hash('sha256', $original), 0, 16);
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
        self::assertSame(1, $service->sweepExpired($later));
        $zeroPart = substr($content, 0, 32);
        $zeroKey = '1/uploads/' . $session->id . '/chunks/000000-' . substr(hash('sha256', $zeroPart), 0, 16);
        self::assertFalse($this->storage->exists($zeroKey));
        self::assertSame(UploadSessionState::Expired, $service->session(1, $session->id, 7)->state);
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
}
