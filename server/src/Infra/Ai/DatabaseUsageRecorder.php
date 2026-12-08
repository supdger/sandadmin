<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiUsageRecord;
use Sandadmin\Domain\Ai\AiUsageRecorder;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Task\Clock;

/** 候选表 sand_ai_usage 的持久化计量记录器；表结构见 server/docs/ai-core-runtime.md。 */
final class DatabaseUsageRecorder implements AiUsageRecorder
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeGenerator $ids,
        private readonly Clock $clock,
    ) {
    }

    public function record(AiUsageRecord $record): void
    {
        $this->connection->insert('sand_ai_usage', [
            'id' => $this->ids->next(),
            'org_id' => $record->orgId,
            'scene' => $record->scene,
            'operation' => $record->operation->value,
            'provider' => $record->provider,
            'model' => $record->model,
            'prompt_tokens' => $record->usage->promptTokens,
            'completion_tokens' => $record->usage->completionTokens,
            'cost_micros' => $record->usage->costMicros,
            'currency' => $record->usage->currency,
            'latency_ms' => $record->latencyMs,
            'succeeded' => $this->encodeBool($record->succeeded),
            'failure_kind' => $record->failureKind,
            'request_id' => $record->requestId,
            'create_time' => $this->dialect()->formatTime($this->clock->now()),
        ]);
    }

    private function encodeBool(bool $value): int|string
    {
        if ($this->dialect()->isMysql()) {
            return $value ? 1 : 0;
        }

        return $value ? 'true' : 'false';
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
