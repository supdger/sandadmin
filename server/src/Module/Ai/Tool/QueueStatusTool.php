<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai\Tool;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 异步任务与死信状态只读工具；死信按现有 payload 元数据口径统计，不臆造表。 */
final readonly class QueueStatusTool implements AiToolHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function handle(AiToolContext $context, array $arguments): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT state, COUNT(*) AS state_count FROM sand_system_task_run GROUP BY state',
        );
        $states = ['queued' => 0, 'running' => 0, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $state = is_string($row['state'] ?? null) ? $row['state'] : '';
            $count = is_numeric($row['state_count'] ?? null) ? (int) $row['state_count'] : 0;
            if (array_key_exists($state, $states)) {
                $states[$state] = $count;
            }
        }
        $now = gmdate('Y-m-d H:i:s');
        $expired = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_task_run WHERE state = :state AND lease_expire_time IS NOT NULL AND lease_expire_time < :now',
            ['state' => 'running', 'now' => $now],
        );
        $payloadText = $this->connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
            ? 'payload::text'
            : 'CAST(payload AS CHAR)';
        $dead = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_task_run WHERE state = :state AND ' . $payloadText . ' LIKE :needle',
            ['state' => 'failed', 'needle' => '%dead_letter_time%'],
        );
        $recent = $this->connection->fetchAllAssociative(
            'SELECT public_id, type, state, progress, error_message, create_time FROM sand_system_task_run'
            . ' WHERE state IN (:running, :failed) ORDER BY id DESC LIMIT :lim',
            ['running' => 'running', 'failed' => 'failed', 'lim' => 5],
            ['lim' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
        $items = [];
        foreach ($recent as $row) {
            $items[] = [
                'id' => is_string($row['public_id'] ?? null) ? $row['public_id'] : '',
                'type' => is_string($row['type'] ?? null) ? $row['type'] : '',
                'state' => is_string($row['state'] ?? null) ? $row['state'] : '',
                'progress' => is_numeric($row['progress'] ?? null) ? (int) $row['progress'] : 0,
                'error_message' => is_string($row['error_message'] ?? null) ? $row['error_message'] : '',
                'create_time' => is_string($row['create_time'] ?? null) ? $row['create_time'] : '',
            ];
        }

        return [
            'queued_count' => $states['queued'],
            'running_count' => $states['running'],
            'succeeded_count' => $states['succeeded'],
            'failed_count' => $states['failed'],
            'cancelled_count' => $states['cancelled'],
            'expired_lease_count' => is_numeric($expired) ? (int) $expired : 0,
            'dead_letter_count' => is_numeric($dead) ? (int) $dead : 0,
            'items' => $items,
        ];
    }
}
