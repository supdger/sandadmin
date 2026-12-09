<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Support;

use Doctrine\DBAL\Connection;

/** SandAI 候选表的真实库测试结构；只服务 integration 测试，不执行仓库迁移。 */
final class AiTestSchema
{
    public const TABLES = [
        'sand_ai_usage',
        'sand_ai_tool_audit',
        'sand_ai_confirmation',
        'sand_ai_org_config',
        'sand_ai_quota',
        'sand_ai_quota_lease',
    ];

    public static function recreate(Connection $conn): void
    {
        self::drop($conn);
        $driver = (string) ($conn->getParams()['driver'] ?? '');
        $time = $driver === 'pdo_mysql' ? 'datetime' : 'timestamptz';
        $bool = $driver === 'pdo_mysql' ? 'tinyint(1)' : 'boolean';
        $conn->executeStatement("CREATE TABLE sand_ai_usage (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            scene varchar(64) NOT NULL,
            operation varchar(16) NOT NULL,
            provider varchar(64) NOT NULL,
            model varchar(128) NOT NULL,
            prompt_tokens bigint NOT NULL,
            completion_tokens bigint NOT NULL,
            cost_micros bigint NOT NULL,
            currency char(3) NOT NULL,
            latency_ms integer NOT NULL,
            succeeded {$bool} NOT NULL,
            failure_kind varchar(32) NULL,
            request_id varchar(128) NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_tool_audit (
            id bigint PRIMARY KEY,
            org_id bigint NOT NULL,
            actor_id bigint NOT NULL,
            request_id varchar(128) NOT NULL,
            tool varchar(64) NOT NULL,
            tier varchar(16) NOT NULL,
            state varchar(16) NOT NULL,
            error_code varchar(64) NULL,
            input_digest char(64) NOT NULL,
            output_digest char(64) NOT NULL,
            latency_ms integer NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_confirmation (
            nonce_hash char(64) PRIMARY KEY,
            expire_time {$time} NOT NULL,
            create_time {$time} NOT NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_org_config (
            org_id bigint PRIMARY KEY,
            enabled {$bool} NOT NULL,
            total_context_tokens integer NOT NULL,
            reserve_output_tokens integer NOT NULL,
            period_token_quota bigint NOT NULL,
            cost_quota_micros bigint NOT NULL,
            cost_currency char(3) NOT NULL,
            create_time {$time} NOT NULL,
            update_time {$time} NOT NULL,
            delete_time {$time} NULL
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_quota (
            org_id bigint NOT NULL,
            period_month varchar(7) NOT NULL,
            used_tokens bigint NOT NULL,
            used_cost_micros bigint NOT NULL,
            create_time {$time} NOT NULL,
            update_time {$time} NOT NULL,
            PRIMARY KEY (org_id, period_month)
        )");
        $conn->executeStatement("CREATE TABLE sand_ai_quota_lease (
            lease_id varchar(32) PRIMARY KEY,
            org_id bigint NOT NULL,
            period_month varchar(7) NOT NULL,
            reserved_tokens bigint NOT NULL,
            reserved_cost_micros bigint NOT NULL,
            expire_time {$time} NOT NULL,
            create_time {$time} NOT NULL
        )");
    }

    public static function drop(Connection $conn): void
    {
        foreach (self::TABLES as $table) {
            $conn->executeStatement('DROP TABLE IF EXISTS ' . $table);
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
