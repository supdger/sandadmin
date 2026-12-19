<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai\Tool;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolHandler;

/** 最近安全审计摘要只读工具；参数限定小时数与条数，结果只做聚合采样。 */
final readonly class AuditSummaryTool implements AiToolHandler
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
        $hours = is_int($arguments['hours'] ?? null) ? $arguments['hours'] : 24;
        $limit = is_int($arguments['limit'] ?? null) ? $arguments['limit'] : 10;
        $since = date('Y-m-d H:i:s', time() - $hours * 3600);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, actor_name, module, action, action_text, succeeded, create_time'
            . ' FROM sand_system_audit_log WHERE create_time >= :since ORDER BY id DESC LIMIT :lim',
            ['since' => $since, 'lim' => $limit],
            ['lim' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
        $total = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log WHERE create_time >= :since',
            ['since' => $since],
        );
        $failed = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM sand_system_audit_log WHERE create_time >= :since AND succeeded = FALSE',
            ['since' => $since],
        );
        $items = [];
        $actions = [];
        foreach ($rows as $row) {
            $action = self::str($row['action'] ?? '');
            $actions[$action] = ($actions[$action] ?? 0) + 1;
            $items[] = [
                'id' => self::strId($row['id'] ?? null),
                'actor_name' => self::str($row['actor_name'] ?? ''),
                'module' => self::str($row['module'] ?? ''),
                'action' => $action,
                'action_text' => self::str($row['action_text'] ?? ''),
                'succeeded' => self::bool($row['succeeded'] ?? false),
                'create_time' => self::str($row['create_time'] ?? ''),
            ];
        }
        arsort($actions);
        $topActions = [];
        foreach (array_slice($actions, 0, 5, true) as $name => $count) {
            $topActions[] = ['action' => $name, 'count' => $count];
        }

        return [
            'hours' => $hours,
            'total_count' => is_numeric($total) ? (int) $total : 0,
            'failed_count' => is_numeric($failed) ? (int) $failed : 0,
            'top_actions' => $topActions,
            'items' => $items,
        ];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function strId(mixed $value): string
    {
        return is_numeric($value) ? (string) $value : '';
    }

    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
