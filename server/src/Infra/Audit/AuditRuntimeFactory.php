<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Domain\Audit\AuditEventFactory;
use Sandadmin\Domain\Audit\AuditRecorder;
use Sandadmin\Domain\Audit\AuditRedactionPipeline;
use Sandadmin\Domain\Stream\StreamTicker;

/** 组装审计运行时；所有可替换点显式注入，测试与生产共用同一条装配路径。 */
final class AuditRuntimeFactory
{
    public static function create(
        Connection $connection,
        int $batchSize = 100,
        int $maxBuffered = 1000,
        int $maxBufferedBytes = 4194304,
        float $flushSeconds = 1.0,
        float $shutdownSweepSeconds = 0.1,
        float $shutdownReportSeconds = 8.0,
        ?StreamTicker $ticker = null,
    ): AuditRuntime {
        return self::createLazy(
            static fn (): Connection => $connection,
            $batchSize,
            $maxBuffered,
            $maxBufferedBytes,
            $flushSeconds,
            $shutdownSweepSeconds,
            $shutdownReportSeconds,
            $ticker,
        );
    }

    /**
     * @param \Closure(): Connection $connectionFactory 必须返回审计专用独立连接；
     *        不得返回请求/业务事务共用的进程连接。工厂在每个批次边界重新求值，
     *        持有 ProcessDatabase 的实现应在那里 beginUse() 后再返回连接。
     */
    public static function createLazy(
        \Closure $connectionFactory,
        int $batchSize = 100,
        int $maxBuffered = 1000,
        int $maxBufferedBytes = 4194304,
        float $flushSeconds = 1.0,
        float $shutdownSweepSeconds = 0.1,
        float $shutdownReportSeconds = 8.0,
        ?StreamTicker $ticker = null,
    ): AuditRuntime {
        $sink = new LazyAuditSink($connectionFactory);
        $buffer = new AuditEventBuffer($sink, $batchSize, $maxBuffered, $maxBufferedBytes);
        $factory = new AuditEventFactory(
            AuditRedactionPipeline::strict(),
            new SnowflakeAuditIds(),
            new SystemAuditClock(),
        );

        return new AuditRuntime(
            new AuditRecorder($factory, $buffer, $sink),
            $buffer,
            new AuditFlushWorker($buffer, $ticker, $flushSeconds, $shutdownSweepSeconds, $shutdownReportSeconds),
        );
    }
}
