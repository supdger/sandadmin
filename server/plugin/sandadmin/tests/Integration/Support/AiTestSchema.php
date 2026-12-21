<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\Connection;

/** SandAI integration 测试数据清理口；表结构必须由仓库迁移真实创建，测试不复刻 DDL。 */
final class AiTestSchema
{
    public const TABLES = [
        'sand_ai_knowledge_chunk',
        'sand_ai_knowledge_document',
        'sand_ai_knowledge_collection',
        'sand_ai_usage',
        'sand_ai_tool_audit',
        'sand_ai_confirmation',
        'sand_ai_org_config',
        'sand_ai_quota',
        'sand_ai_quota_lease',
        'sand_ai_message',
        'sand_ai_conversation',
        'sand_ai_provider',
    ];

    public static function reset(Connection $conn): void
    {
        foreach (self::TABLES as $table) {
            $conn->executeStatement('DELETE FROM ' . $table);
        }
    }

    /** @param list<int> $orgIds */
    public static function seedOrgs(Connection $conn, array $orgIds, int $tokenQuota = 1000, int $costQuota = 1000): void
    {
        foreach ($orgIds as $org) {
            $conn->insert('sand_ai_org_config', [
                'org_id' => $org,
                'enabled' => 1,
                'total_context_tokens' => 200,
                'reserve_output_tokens' => 20,
                'period_token_quota' => $tokenQuota,
                'cost_quota_micros' => $costQuota,
                'cost_currency' => 'USD',
                'create_time' => '2026-11-10 00:00:00',
                'update_time' => '2026-11-10 00:00:00',
            ]);
        }
    }
}
