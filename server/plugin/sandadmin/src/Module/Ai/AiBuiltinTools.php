<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\Tool\AuditSummaryTool;
use Sandadmin\Module\Ai\Tool\KnowledgeSearchTool;
use Sandadmin\Module\Ai\Tool\OrgStatsTool;
use Sandadmin\Module\Ai\Tool\QueueStatusTool;
use Sandadmin\Module\Ai\Tool\SystemHealthTool;

/** SandAI 内置只读工具与默认 Agent 登记处；工具实现只走数据库读查询，权限在沙箱内先行。 */
final readonly class AiBuiltinTools
{
    public static function register(AiToolRegistry $registry, Connection $connection, AiKnowledgeService $knowledge): void
    {
        $registry->register(new AiToolSpec(
            'system_health',
            ErrorText::detail('ai_tool_system_health_title'),
            AiToolTier::Read,
            'ai:health:index',
            self::emptyInput(),
            self::healthOutput(),
            new SystemHealthTool($connection),
            null,
            AiToolSpec::HOST_OWNER,
            ErrorText::detail('ai_tool_system_health_description'),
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
            null,
            AiToolSpec::HOST_OWNER,
            ErrorText::detail('ai_tool_audit_log_summary_description'),
        ));
        $registry->register(new AiToolSpec(
            'task_queue_status',
            ErrorText::detail('ai_tool_task_queue_status_title'),
            AiToolTier::Read,
            'ai:task:index',
            self::emptyInput(),
            self::taskOutput(),
            new QueueStatusTool($connection),
            null,
            AiToolSpec::HOST_OWNER,
            ErrorText::detail('ai_tool_task_queue_status_description'),
        ));
        $registry->register(new AiToolSpec(
            'org_role_stats',
            ErrorText::detail('ai_tool_org_role_stats_title'),
            AiToolTier::Read,
            'ai:org:index',
            self::emptyInput(),
            self::orgOutput(),
            new OrgStatsTool($connection),
            null,
            AiToolSpec::HOST_OWNER,
            ErrorText::detail('ai_tool_org_role_stats_description'),
        ));
        $registry->register(new AiToolSpec(
            KnowledgeSearchTool::NAME,
            ErrorText::detail('ai_tool_knowledge_search_title'),
            AiToolTier::Read,
            'ai:knowledge:search',
            KnowledgeSearchTool::inputSchema(),
            KnowledgeSearchTool::outputSchema(),
            new KnowledgeSearchTool($knowledge),
            null,
            AiToolSpec::HOST_OWNER,
            ErrorText::detail('ai_tool_knowledge_search_description'),
        ));
    }

    /** 宿主默认 Agent：沿用内置系统提示词与四个只读诊断工具，不绑定任何知识库作用域。 */
    public static function defaultAgent(): AiAgentSpec
    {
        return new AiAgentSpec(
            AiAgentSpec::DEFAULT_KEY,
            ErrorText::detail('ai_agent_default_title'),
            ErrorText::detail('ai_system_prompt'),
            ['system_health', 'audit_log_summary', 'task_queue_status', 'org_role_stats'],
            'ai:conversation:chat',
        );
    }

    /** @return array<string, mixed> */
    private static function emptyInput(): array
    {
        return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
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
