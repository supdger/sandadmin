<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Application\File\Chunk;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\File\BoundedCopier;
use Sandadmin\Application\File\Chunk\ChunkUploadHttp;
use Sandadmin\Application\File\Chunk\ChunkUploadPolicy;
use Sandadmin\Application\File\Chunk\ChunkUploadService;
use Sandadmin\Application\File\FileSignatureValidator;
use Sandadmin\Domain\File\FileActor;
use Sandadmin\Infra\File\FinfoMimeSniffer;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Tests\Support\FakeFileRepository;
use Sandadmin\Tests\Support\FakeUploadStore;
use Sandadmin\Tests\Support\FileKit;

final class ChunkUploadHttpTest extends TestCase
{
    private const PNG_HEAD = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0DIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = FileKit::scratchRoot();
    }

    protected function tearDown(): void
    {
        FileKit::removeTree($this->root);
    }

    private function service(): ChunkUploadService
    {
        $storage = LocalFileStorage::open($this->root, 1);

        return new ChunkUploadService(
            $storage,
            new FakeUploadStore(),
            new FakeFileRepository(),
            new ChunkUploadPolicy(maxBytes: 4096, minChunkBytes: 4, maxChunkBytes: 64, maxChunks: 16, sessionTtlSeconds: 60),
            new BoundedCopier(),
            new FinfoMimeSniffer(),
            new FileSignatureValidator(),
        );
    }

    public function testBeginValidatesJsonAndRequiresLogin(): void
    {
        $service = $this->service();
        $outcome = ChunkUploadHttp::begin($service, null, [], 'req-1');
        self::assertSame(401, $outcome['status']);

        $outcome = ChunkUploadHttp::begin($service, new FileActor(7, [], 1), [
            'original_name' => 'image.png',
            'size_bytes' => 10,
            'chunk_size' => 4,
            'sha256' => 'bad',
        ], 'req-1');
        self::assertSame(400, $outcome['status']);
        $body = $outcome['body'];
        $fields = $body['fields'] ?? null;
        self::assertIsArray($fields);
        self::assertArrayHasKey('sha256', $fields);
    }

    public function testHttpAssemblyCompletesUploadAndHidesOtherUsersSession(): void
    {
        $service = $this->service();
        $actor = new FileActor(7, [], 1);
        $content = self::PNG_HEAD . str_repeat('a', 55);
        $begin = ChunkUploadHttp::begin($service, $actor, [
            'original_name' => 'image.png',
            'size_bytes' => strlen($content),
            'chunk_size' => 32,
            'sha256' => hash('sha256', $content),
            'visibility' => 'private',
        ], 'req-1');
        self::assertSame(200, $begin['status']);
        $data = $begin['body']['data'];
        self::assertIsArray($data);
        $sessionId = $data['upload_session_id'] ?? '';
        self::assertIsString($sessionId);
        self::assertSame([0, 1, 2], $data['missing_indexes']);

        $part = substr($content, 0, 32);
        $stream = FileKit::stream($part);
        $written = ChunkUploadHttp::writeChunk(
            $service,
            $actor,
            $sessionId,
            '0',
            $stream,
            hash('sha256', $part),
            'req-1',
        );
        fclose($stream);
        self::assertSame(200, $written['status']);
        $writtenPayload = $written['body']['data'] ?? null;
        self::assertIsArray($writtenPayload);
        self::assertSame([0], $writtenPayload['uploaded_indexes']);

        for ($index = 1; $index < 3; $index++) {
            $part = substr($content, $index * 32, 32);
            $stream = FileKit::stream($part);
            ChunkUploadHttp::writeChunk($service, $actor, $sessionId, (string) $index, $stream, null, 'req-1');
            fclose($stream);
        }
        $completed = ChunkUploadHttp::complete($service, $actor, $sessionId, 'req-1');
        self::assertSame(200, $completed['status']);
        $completedPayload = $completed['body']['data'] ?? null;
        self::assertIsArray($completedPayload);
        self::assertSame('completed', $completedPayload['state']);
        self::assertArrayHasKey('file_id', $completedPayload);
        self::assertArrayNotHasKey('storage_key', $completedPayload);

        $other = ChunkUploadHttp::show($service, new FileActor(8, [], 1), $sessionId, 'req-1');
        self::assertSame(404, $other['status']);
        self::assertSame('文件不存在', $other['body']['message']);
    }
}
