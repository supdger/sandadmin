<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiQuotaLease;
use Sandadmin\Domain\Ai\AiQuotaStore;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Task\Clock;

/**
 * 数据库共享配额账本。配额行做组织+月的串行锁点，未过期 lease 行计入预留；
 * settle 删除 lease 并把实际用量加入已用计数，release 只删除 lease。
 */
final class DatabaseQuotaStore implements AiQuotaStore
{
    private const LEASE_SECONDS = 180;

    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeGenerator $ids,
        private readonly Clock $clock,
    ) {
    }

    public function reserve(int $orgId, string $period, int $tokens, int $costMicros, int $tokenLimit, int $costLimit): AiQuotaLease
    {
        $this->assertAmounts($tokens, $costMicros);
        if (preg_match('/^\d{4}-\d{2}$/', $period) !== 1) {
            throw new \InvalidArgumentException('AI 配额周期必须是 YYYY-MM');
        }

        return $this->connection->transactional(function () use ($orgId, $period, $tokens, $costMicros, $tokenLimit, $costLimit): AiQuotaLease {
            $now = $this->clock->now();
            $counter = $this->lockCounter($orgId, $period, $now);
            $held = $this->heldAmounts($orgId, $period, $now);
            $usedTokens = $counter['tokens'] + $held['tokens'];
            $usedCost = $counter['cost'] + $held['cost'];
            if (($tokenLimit > 0 && $usedTokens + $tokens > $tokenLimit)
                || ($costLimit > 0 && $usedCost + $costMicros > $costLimit)) {
                throw new AiException('组织 AI 配额不足', 'AI_QUOTA_EXCEEDED');
            }
            $leaseId = (string) $this->ids->next();
            $this->connection->insert('sand_ai_quota_lease', [
                'lease_id' => $leaseId,
                'org_id' => $orgId,
                'period_month' => $period,
                'reserved_tokens' => $tokens,
                'reserved_cost_micros' => $costMicros,
                'expire_time' => $this->timeString($now->modify('+' . self::LEASE_SECONDS . ' seconds')),
                'create_time' => $this->timeString($now),
            ]);

            return new AiQuotaLease($leaseId, $orgId, $period, $tokens, $costMicros);
        });
    }

    public function settle(AiQuotaLease $lease, int $consumedTokens, int $consumedCostMicros): void
    {
        $this->assertAmounts($consumedTokens, $consumedCostMicros);
        if ($consumedTokens > $lease->reservedTokens || $consumedCostMicros > $lease->reservedCostMicros) {
            throw new AiException('AI 配额结算量超过预留量', 'AI_QUOTA_LEASE');
        }
        $this->connection->transactional(function () use ($lease, $consumedTokens, $consumedCostMicros): null {
            $now = $this->clock->now();
            $this->lockCounter($lease->orgId, $lease->period, $now);
            $row = $this->connection->fetchAssociative(
                'SELECT lease_id FROM sand_ai_quota_lease'
                . ' WHERE lease_id = :lease AND org_id = :org AND period_month = :period FOR UPDATE',
                ['lease' => $lease->leaseId, 'org' => $lease->orgId, 'period' => $lease->period],
            );
            if ($row === false) {
                throw new AiException('AI 配额预留凭据不存在', 'AI_QUOTA_LEASE');
            }
            $this->connection->delete('sand_ai_quota_lease', ['lease_id' => $lease->leaseId]);
            $this->connection->executeStatement(
                'UPDATE sand_ai_quota SET used_tokens = used_tokens + :tokens,'
                . ' used_cost_micros = used_cost_micros + :cost, update_time = :time'
                . ' WHERE org_id = :org AND period_month = :period',
                [
                    'tokens' => $consumedTokens,
                    'cost' => $consumedCostMicros,
                    'time' => $this->timeString($now),
                    'org' => $lease->orgId,
                    'period' => $lease->period,
                ],
            );

            return null;
        });
    }

    public function release(AiQuotaLease $lease): void
    {
        $this->connection->transactional(function () use ($lease): null {
            $this->lockCounter($lease->orgId, $lease->period, $this->clock->now());
            $this->connection->executeStatement(
                'DELETE FROM sand_ai_quota_lease WHERE lease_id = :lease AND org_id = :org AND period_month = :period',
                ['lease' => $lease->leaseId, 'org' => $lease->orgId, 'period' => $lease->period],
            );

            return null;
        });
    }

    /** 清理不再参与预留合计的过期 lease；定时任务可调用，运行层结算不依赖它。 */
    public function pruneExpired(): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM sand_ai_quota_lease WHERE expire_time < :now',
            ['now' => $this->timeString($this->clock->now())],
        );
    }

    /** @return array{tokens: int, cost: int} */
    private function lockCounter(int $orgId, string $period, \DateTimeImmutable $now): array
    {
        $time = $this->timeString($now);
        $this->connection->executeStatement(
            'INSERT INTO sand_ai_quota (org_id, period_month, used_tokens, used_cost_micros, create_time, update_time)'
            . ' VALUES (:org, :period, 0, 0, :ctime, :utime) '
            . $this->dialect()->upsertNothingClause(['org_id', 'period_month']),
            ['org' => $orgId, 'period' => $period, 'ctime' => $time, 'utime' => $time],
        );
        $row = $this->connection->fetchAssociative(
            'SELECT used_tokens, used_cost_micros FROM sand_ai_quota'
            . ' WHERE org_id = :org AND period_month = :period FOR UPDATE',
            ['org' => $orgId, 'period' => $period],
        );
        if ($row === false) {
            throw new \RuntimeException('AI 配额计数行创建失败');
        }

        return [
            'tokens' => $this->intValue($row['used_tokens'] ?? null),
            'cost' => $this->intValue($row['used_cost_micros'] ?? null),
        ];
    }

    /** @return array{tokens: int, cost: int} */
    private function heldAmounts(int $orgId, string $period, \DateTimeImmutable $now): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COALESCE(SUM(reserved_tokens), 0) AS tokens,'
            . ' COALESCE(SUM(reserved_cost_micros), 0) AS cost'
            . ' FROM sand_ai_quota_lease'
            . ' WHERE org_id = :org AND period_month = :period AND expire_time > :now',
            ['org' => $orgId, 'period' => $period, 'now' => $this->timeString($now)],
        );
        if ($row === false) {
            throw new \RuntimeException('AI 配额预留合计读取失败');
        }

        return [
            'tokens' => $this->intValue($row['tokens'] ?? null),
            'cost' => $this->intValue($row['cost'] ?? null),
        ];
    }

    private function assertAmounts(int $tokens, int $costMicros): void
    {
        if ($tokens < 0 || $costMicros < 0) {
            throw new \InvalidArgumentException('AI 配额用量不能为负数');
        }
    }

    private function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('AI 配额计数不是数字');
        }

        return (int) $value;
    }

    private function timeString(\DateTimeImmutable $time): string
    {
        return $this->dialect()->formatTime($time);
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
