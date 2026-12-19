<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use SandWorkflow\Contract\Clock;
use SandWorkflow\Contract\TerminalEventSender;
use SandWorkflow\Infra\WorkflowStore;

/** 把审批终态出箱事件投递给业务插件；业务结果不回写审批状态，失败只增加重试计数。 */
final class OutboxDispatcher
{
    private const TERMINAL_EVENTS = ['instance_completed', 'instance_rejected', 'instance_withdrawn', 'instance_terminated'];

    public function __construct(
        private readonly WorkflowStore $store,
        private readonly CallbackSigner $signer,
        private readonly Clock $clock,
    ) {
    }

    /** @return array{sent: int, failed: int, skipped: int} */
    public function dispatchPending(int $orgId, TerminalEventSender $sender, string $secret, string $keyId, int $limit = 100): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($this->store->pendingTerminalOutbox($orgId, $limit) as $row) {
            $type = (string) ($row['event_type'] ?? '');
            $outboxId = self::intValue($row['id'] ?? 0);
            if (!in_array($type, self::TERMINAL_EVENTS, true)) {
                $result['skipped']++;
                continue;
            }
            $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            $event = array_merge($payload, [
                'spec_version' => 'sand-workflow-terminal-v1',
                'event_key' => (string) $row['event_key'],
                'event_type' => $type,
                'occurred_time' => (string) $row['create_time'],
                'org_id' => (string) self::intValue($row['org_id'] ?? 0),
                'instance_id' => (string) self::intValue($row['instance_id'] ?? 0),
            ]);
            $time = $this->clock->now()->format('Y-m-d H:i:s.u');
            try {
                $signed = $this->signer->sign($event, $secret, $keyId);
                $sender->send($event, $signed['headers'], $signed['body']);
                $this->store->updateOutboxState($orgId, $outboxId, 'sent', $time, false);
                $result['sent']++;
            } catch (\Throwable) {
                $this->store->updateOutboxState($orgId, $outboxId, 'failed', $time, true);
                $result['failed']++;
            }
        }

        return $result;
    }

    private static function intValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/', $value) === 1) {
            return (int) $value;
        }

        return 0;
    }
}
