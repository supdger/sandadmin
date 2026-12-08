<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiOrgConfig;
use Sandadmin\Domain\Ai\AiOrgStore;

/** 候选表 sand_ai_org_config 的组织配置读取器；不存在时返回 null，由运行层 fail-closed。 */
final readonly class DatabaseOrgStore implements AiOrgStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(int $orgId): ?AiOrgConfig
    {
        $row = $this->connection->fetchAssociative(
            'SELECT org_id, enabled, total_context_tokens, reserve_output_tokens, period_token_quota, cost_quota_micros, cost_currency'
            . ' FROM sand_ai_org_config WHERE org_id = :org AND delete_time IS NULL',
            ['org' => $orgId],
        );
        if ($row === false) {
            return null;
        }
        $enabled = $row['enabled'] ?? false;
        $total = $row['total_context_tokens'] ?? 0;
        $reserve = $row['reserve_output_tokens'] ?? 0;
        $tokenQuota = $row['period_token_quota'] ?? 0;
        $costQuota = $row['cost_quota_micros'] ?? 0;
        $costCurrency = $row['cost_currency'] ?? null;
        if (!is_numeric($total) || !is_numeric($reserve) || !is_numeric($tokenQuota) || !is_numeric($costQuota)) {
            throw new \RuntimeException('AI 组织配置行不是数字');
        }
        if (!is_string($costCurrency)) {
            throw new \RuntimeException('AI 组织配置行缺少成本币种');
        }

        return new AiOrgConfig(
            $orgId,
            $enabled === true || $enabled === 1 || $enabled === '1' || $enabled === 't',
            (int) $total,
            (int) $reserve,
            (int) $tokenQuota,
            (int) $costQuota,
            $costCurrency,
        );
    }
}
