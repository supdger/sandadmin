<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\File;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\File\FileDraft;
use Sandadmin\Domain\File\FileKind;
use Sandadmin\Domain\File\FilePurpose;
use Sandadmin\Domain\File\FileUsage;
use Sandadmin\Domain\File\FileVisibility;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\FileCleanupTaskHandler;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\File\PdoFileRepository;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskClaimPolicy;
use Sandadmin\Task\TaskDispatcher;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRuntime;
use Sandadmin\Tests\Integration\Support\PgFileCase;
use Sandadmin\Tests\Support\FileKit;

/**
 * cleanup.files 处理器真实库验收：只清 30 天前、已跟踪且当前无引用的附件。
 * 需要 SAND_TEST_DB_URL。
 */
#[Group('integration')]
final class FileCleanupTaskHandlerTest extends PgFileCase
{
    public function testCleanupDeletesOnlyUnusedTrackedFilesOlderThanThirtyDays(): void
    {
        $root = FileKit::scratchRoot();
        try {
            $storage = LocalFileStorage::open($root, null);
            $repository = new PdoFileRepository(self::pdo());
            $oldUnused = $this->addFile($repository, $storage, 'old-unused.txt', true, true);
            $recentUnused = $this->addFile($repository, $storage, 'recent-unused.txt', true, false);
            $oldUntracked = $this->addFile($repository, $storage, 'old-untracked.txt', false, true);
            $oldUsed = $this->addFile($repository, $storage, 'old-used.txt', true, true);
            $repository->addUsage(new FileUsage($oldUsed['id'], 'announcement', 'a-1', '公告附件'));
            $oldAvatar = $this->addFile($repository, $storage, 'old-avatar.txt', true, true);
            self::pdo()->prepare('UPDATE sand_system_user SET avatar_file_id = :file_id WHERE id = :user_id')
                ->execute(['file_id' => $oldAvatar['id'], 'user_id' => self::$userId]);

            $store = new PdoTaskStore(self::pdo());
            $clock = new SystemClock();
            $dispatcher = new TaskDispatcher($store, $clock);
            $queued = $dispatcher->dispatch('cleanup.files', [], self::$userId, 'cleanup-handler-test');
            $claimed = $store->claimNext('cleanup-test-worker', $clock->now(), new TaskClaimPolicy(60, 3, [], 4));
            self::assertNotNull($claimed);
            self::assertSame($queued->publicId, $claimed->publicId);
            $leaseToken = $claimed->leaseToken;
            self::assertIsString($leaseToken);

            $handler = new FileCleanupTaskHandler(self::pdo(), $root);
            $emulatePrepares = self::pdo()->getAttribute(\PDO::ATTR_EMULATE_PREPARES);
            self::pdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
            try {
                $result = $handler->handle(
                    $claimed,
                    new TaskProgress($store, $clock, $claimed->publicId, $leaseToken, 60, null),
                );
            } finally {
                self::pdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, $emulatePrepares === true);
            }

            self::assertSame(['scanned' => 1, 'deleted' => 1, 'failed' => 0], $result);
            self::assertFalse($storage->exists($oldUnused['storage_key']));
            self::assertNull($repository->findById($oldUnused['id']));
            foreach ([$recentUnused, $oldUntracked, $oldUsed, $oldAvatar] as $kept) {
                self::assertTrue($storage->exists($kept['storage_key']));
                self::assertNotNull($repository->findById($kept['id']));
            }
        } finally {
            self::pdo()->prepare('UPDATE sand_system_user SET avatar_file_id = NULL WHERE id = ?')
                ->execute([self::$userId]);
            FileKit::removeTree($root);
        }
    }

    public function testRuntimeCatalogIncludesCleanupHandler(): void
    {
        $runtime = TaskRuntime::fromPdo(self::pdo(), [], 'cleanup-test-worker');
        $handler = $runtime->handlers->forType('cleanup.files');

        self::assertInstanceOf(FileCleanupTaskHandler::class, $handler);
    }

    /** @return array{id: int, storage_key: string} */
    private function addFile(PdoFileRepository $repository, LocalFileStorage $storage, string $name, bool $tracked, bool $old): array
    {
        $content = 'cleanup-' . $name;
        $storageKey = 'org/1/' . substr(hash('sha256', $name), 0, 32);
        $stream = FileKit::stream($content);
        try {
            $storage->put($storageKey, $stream, strlen($content));
        } finally {
            fclose($stream);
        }
        $id = $repository->insert(new FileDraft(
            originalName: $name,
            kind: FileKind::Document,
            mediaType: 'text/plain',
            extension: 'txt',
            sizeBytes: strlen($content),
            sha256: hash('sha256', $content),
            storageKey: $storageKey,
            visibility: FileVisibility::Private,
            purpose: FilePurpose::Attachment,
            usageTracked: $tracked,
            uploaderId: self::$userId,
        ));
        if ($old) {
            $dialect = SqlDialect::fromPdo(self::pdo());
            $time = $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-31 days'));
            self::pdo()->prepare('UPDATE sand_system_file SET create_time = :time WHERE id = :id')
                ->execute(['time' => $time, 'id' => $id]);
        }

        return ['id' => $id, 'storage_key' => $storageKey];
    }
}
