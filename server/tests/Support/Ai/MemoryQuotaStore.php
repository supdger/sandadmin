<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;

use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiQuotaLease;
use Sandadmin\Domain\Ai\AiQuotaStore;

final class MemoryQuotaStore implements AiQuotaStore
{
    /** @var array<string, array{tokens: int, cost: int}> */
    private array $used = [];

    /** @var array<string, array{org: int, period: string, tokens: int, cost: int}> */
    private array $leases = [];

    private int $next = 0;

    public ?int $lastLeaseSeconds = null;

    public function reserve(int $orgId, string $period, int $tokens, int $costMicros, int $tokenLimit, int $costLimit, int $leaseSeconds = 180): AiQuotaLease
    {
        $key = $this->key($orgId, $period);
        $current = $this->used[$key] ?? ['tokens' => 0, 'cost' => 0];
        if (($tokenLimit > 0 && $current['tokens'] + $tokens > $tokenLimit)
            || ($costLimit > 0 && $current['cost'] + $costMicros > $costLimit)) {
            throw new AiException('组织 AI 配额不足', 'AI_QUOTA_EXCEEDED');
        }
        $this->next++;
        $this->lastLeaseSeconds = $leaseSeconds;
        $leaseId = 'lease-' . $this->next;
        $this->leases[$leaseId] = ['org' => $orgId, 'period' => $period, 'tokens' => $tokens, 'cost' => $costMicros];
        $this->used[$key] = ['tokens' => $current['tokens'] + $tokens, 'cost' => $current['cost'] + $costMicros];

        return new AiQuotaLease($leaseId, $orgId, $period, $tokens, $costMicros);
    }

    public function settle(AiQuotaLease $lease, int $consumedTokens, int $consumedCostMicros): void
    {
        if ($consumedTokens > $lease->reservedTokens || $consumedCostMicros > $lease->reservedCostMicros) {
            throw new AiException('AI 配额结算量超过预留量', 'AI_QUOTA_LEASE');
        }
        $held = $this->leases[$lease->leaseId] ?? null;
        if (!is_array($held) || $held['org'] !== $lease->orgId || $held['period'] !== $lease->period) {
            throw new AiException('AI 配额预留凭据不存在', 'AI_QUOTA_LEASE');
        }
        $key = $this->key($lease->orgId, $lease->period);
        $current = $this->used[$key] ?? ['tokens' => 0, 'cost' => 0];
        $this->used[$key] = [
            'tokens' => max(0, $current['tokens'] + $consumedTokens - $held['tokens']),
            'cost' => max(0, $current['cost'] + $consumedCostMicros - $held['cost']),
        ];
        unset($this->leases[$lease->leaseId]);
    }

    public function release(AiQuotaLease $lease): void
    {
        $held = $this->leases[$lease->leaseId] ?? null;
        if (!is_array($held)) {
            return;
        }
        $key = $this->key($lease->orgId, $lease->period);
        $current = $this->used[$key] ?? ['tokens' => 0, 'cost' => 0];
        $this->used[$key] = [
            'tokens' => max(0, $current['tokens'] - $held['tokens']),
            'cost' => max(0, $current['cost'] - $held['cost']),
        ];
        unset($this->leases[$lease->leaseId]);
    }

    /** @return array{tokens: int, cost: int} */
    public function usage(int $orgId, string $period): array
    {
        return $this->used[$this->key($orgId, $period)] ?? ['tokens' => 0, 'cost' => 0];
    }

    private function key(int $orgId, string $period): string
    {
        return $orgId . ':' . $period;
    }
}
