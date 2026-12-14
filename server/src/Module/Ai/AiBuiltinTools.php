<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\Tool\AuditSummaryTool;
use Sandadmin\Module\Ai\Tool\OrgStatsTool;
use Sandadmin\Module\Ai\Tool\QueueStatusTool;
use Sandadmin\Module\Ai\Tool\SystemHealthTool;

/** SandAI 内置只读工具登记处；工具实现只走数据库读查询，权限在沙箱内先行。 */
final readonly class AiBuiltinTools
{
    public static function register(AiToolRegistry $registry, Connection $connection): void
    {
        $registry->register(new AiToolSpec(
            'system_health',
            ErrorText::detail('ai_tool_system_health_title'),
            AiToolTier::Read,
            'ai:health:index',
            self::emptyInput(),
            self::healthOutput(),
            new SystemHealthTool($connection),
        ));
        $registry->register(new AiToolSpec(
            'audit_log_summary',
            ErrorText::detail('ai_tool_audit_log_summary_title'),
            AiToolTier::Read,
            'ai:audit:index',
            [
                'type' => 'object',
                'properties' => [
                    'hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                ],
                'additionalProperties' => false,
            ],
            self::auditOutput(),
            new AuditSummaryTool($connection),
        ));
        $registry->register(new AiToolSpec(
            'task_queue_status',
            ErrorText::detail('ai_tool_task_queue_status_title'),
            AiToolTier::Read,
            'ai:task:index',
            self::emptyInput(),
            self::taskOutput(),
            new QueueStatusTool($connection),
        ));
        $registry->register(new AiToolSpec(
            'org_role_stats',
            ErrorText::detail('ai_tool_org_role_stats_title'),
            AiToolTier::Read,
            'ai:org:index',
            self::emptyInput(),
            self::orgOutput(),
            new OrgStatsTool($connection),
        ));
    }

    /** @return list<array<string, mixed>> */
    public static function openAiTools(): array
    {
        return [
            self::openAiTool('system_health', ErrorText::detail('ai_tool_system_health_description'), self::emptyInput()),
            self::openAiTool('audit_log_summary', ErrorText::detail('ai_tool_audit_log_summary_description'), [
                'type' => 'object',
                'properties' => [
                    'hours' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 168],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                ],
                'additionalProperties' => false,
            ]),
            self::openAiTool('task_queue_status', ErrorText::detail('ai_tool_task_queue_status_description'), self::emptyInput()),
            self::openAiTool('org_role_stats', ErrorText::detail('ai_tool_org_role_stats_description'), self::emptyInput()),
        ];
    }

    /** @return array<string, mixed> */
    private static function emptyInput(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private static function openAiTool(string $name, string $description, array $input): array
    {
        if (($input['properties'] ?? null) === []) {
            $input['properties'] = new \stdClass();
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => $input,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function healthOutput(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['healthy', 'degraded']],
                'php_version' => ['type' => 'string'],
                'database_driver' => ['type' => 'string'],
                'database_ok' => ['type' => 'boolean'],
                'database_error' => ['type' => 'string'],
                'release_version' => ['type' => 'string'],
                'migration_count' => ['type' => 'integer'],
                'server_time' => ['type' => 'string'],
            ],
            'required' => ['status', 'php_version', 'database_driver', 'database_ok', 'database_error', 'release_version', 'migration_count', 'server_time'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function auditOutput(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'hours' => ['type' => 'integer'],
                'total_count' => ['type' => 'integer'],
                'failed_count' => ['type' => 'integer'],
                'top_actions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['action' => ['type' => 'string'], 'count' => ['type' => 'integer']],
                        'required' => ['action', 'count'],
                        'additionalProperties' => false,
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'actor_name' => ['type' => 'string'],
                            'module' => ['type' => 'string'],
                            'action' => ['type' => 'string'],
                            'action_text' => ['type' => 'string'],
                            'succeeded' => ['type' => 'boolean'],
                            'create_time' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'actor_name', 'module', 'action', 'action_text', 'succeeded', 'create_time'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['hours', 'total_count', 'failed_count', 'top_actions', 'items'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function taskOutput(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'queued_count' => ['type' => 'integer'],
                'running_count' => ['type' => 'integer'],
                'succeeded_count' => ['type' => 'integer'],
                'failed_count' => ['type' => 'integer'],
                'cancelled_count' => ['type' => 'integer'],
                'expired_lease_count' => ['type' => 'integer'],
                'dead_letter_count' => ['type' => 'integer'],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'type' => ['type' => 'string'],
                            'state' => ['type' => 'string'],
                            'progress' => ['type' => 'integer'],
                            'error_message' => ['type' => 'string'],
                            'create_time' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'type', 'state', 'progress', 'error_message', 'create_time'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['queued_count', 'running_count', 'succeeded_count', 'failed_count', 'cancelled_count', 'expired_lease_count', 'dead_letter_count', 'items'],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function orgOutput(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'org_id' => ['type' => 'string'],
                'active_user_count' => ['type' => 'integer'],
                'active_role_count' => ['type' => 'integer'],
                'actor_role_count' => ['type' => 'integer'],
                'actor_roles' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'name' => ['type' => 'string'],
                            'code' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'name', 'code'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['org_id', 'active_user_count', 'active_role_count', 'actor_role_count', 'actor_roles'],
            'additionalProperties' => false,
        ];
    }
}
