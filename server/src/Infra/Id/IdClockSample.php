<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 主库时钟样本及采样两侧的本机墙钟/单调钟，单位均为毫秒。 */
final readonly class IdClockSample
{
    public function __construct(
        public int $dbMs,
        public int $wallBeforeMs,
        public int $wallAfterMs,
        public int $monoBeforeMs,
        public int $monoAfterMs,
    ) {
    }

    public function rttMs(): int
    {
        return $this->monoAfterMs - $this->monoBeforeMs;
    }

    /** RTT、墙钟包络和墙钟/单调钟跨度是否都在契约预算内。 */
    public function envelopeValid(): bool
    {
        if ($this->rttMs() > SnowflakeConfig::CLOCK_SAMPLE_RTT_MS || $this->rttMs() < 0) {
            return false;
        }
        if ($this->dbMs < $this->wallBeforeMs - SnowflakeConfig::CLOCK_SAMPLE_RTT_MS
            || $this->dbMs > $this->wallAfterMs + SnowflakeConfig::CLOCK_SAMPLE_RTT_MS) {
            return false;
        }
        $wallSpan = $this->wallAfterMs - $this->wallBeforeMs;

        return abs($wallSpan - $this->rttMs()) <= SnowflakeConfig::CLOCK_SAMPLE_RTT_MS;
    }

    /** DB 到期点换算成本进程单调钟截止，预留 250ms 保守余量。 */
    public function localDeadlineMonoMs(int $dbExpireMs): int
    {
        return $this->monoBeforeMs + ($dbExpireMs - $this->dbMs) - SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS;
    }
}
