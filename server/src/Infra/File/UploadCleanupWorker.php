<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use RuntimeException;
use Sandadmin\Application\File\FileRuntime;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Infra\Db\ProcessDatabase;
use Throwable;
use Workerman\Timer;

/**
 * 分片上传过期清理进程：每分钟限量处理一批；本轮失败不吞掉也不重排，
 * 下一分钟按同一批过期会话重试，避免无限循环占用 worker。
 */
final class UploadCleanupWorker
{
    private const INTERVAL_SECONDS = 60;

    private const BATCH_LIMIT = 100;

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(Timer::class)) {
            throw new RuntimeException('UploadCleanupWorker 需要 Workerman\\Timer，请在 webman 进程内启动');
        }
        $this->sweep();
        Timer::add(self::INTERVAL_SECONDS, function (): void {
            $this->sweep();
        });
    }

    private function sweep(): void
    {
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->beginUse();
            $runtime = FileRuntime::fromWebman();
            if ($runtime === null) {
                return;
            }
            $count = $runtime->chunks->sweepExpired(
                SingleOrgContext::DEFAULT_ORG_ID,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
                self::BATCH_LIMIT,
            );
            if ($count > 0) {
                error_log('upload session cleanup swept ' . $count);
            }
            $database?->assertNoTransaction();
        } catch (Throwable $error) {
            error_log('upload_cleanup sweep 异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }
}
