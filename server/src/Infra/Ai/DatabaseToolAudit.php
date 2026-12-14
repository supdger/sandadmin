<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiToolAudit;
use Sandadmin\Domain\Ai\AiToolEvent;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Task\Clock;

/** 候选表 sand_ai_tool_audit 的持久化审计写入器；只落摘要，不落工具原始秘密。 */
final class DatabaseToolAudit implements AiToolAudit
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeGenerator $ids,
        private readonly Clock $clock,
    ) {
    }

    public function record(AiToolEvent $event): void
    {
        $this->connection->insert('sand_ai_tool_audit', [
            'id' => $this->ids->next(),
            'org_id' => $event->orgId,
            'actor_id' => $event->actorId,
            'request_id' => $event->requestId,
            'tool' => $event->tool,
            'tier' => $event->tier->value,
            'state' => $event->state,
            'error_code' => $event->errorCode,
            'input_digest' => $event->inputDigest,
            'output_digest' => $event->outputDigest,
            'latency_ms' => $event->latencyMs,
            'create_time' => $this->dialect()->formatTime($this->clock->now()),
        ]);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
