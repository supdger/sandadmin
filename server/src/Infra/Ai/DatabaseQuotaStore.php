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
 * 数据库共享配额账本。配额行做组织+月的串行锁点，reserve 先把预留扣进同一计数；
 * settle 只按“实际减预留”调整差额，release 与崩溃清理退还预留，租约过期也不会重复放行额度。
 */
final class DatabaseQuotaStore implements AiQuotaStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly SnowflakeGenerator $ids,
        private readonly Clock $clock,
    ) {
    }

    public function reserve(int $orgId, string $period, int $tokens, int $costMicros, int $tokenLimit, int $costLimit, int $leaseSeconds = 180): AiQuotaLease
    {
        $this->assertAmounts($tokens, $costMicros);
        if (preg_match('/^\d{4}-\d{2}$/', $period) !== 1) {
            throw new \InvalidArgumentException('AI 配额周期必须是 YYYY-MM');
        }

        $leaseSeconds = max(1, $leaseSeconds);

        return $this->connection->transactional(function () use ($orgId, $period, $tokens, $costMicros, $tokenLimit, $costLimit, $leaseSeconds): AiQuotaLease {
            $now = $this->clock->now();
            $counter = $this->lockCounter($orgId, $period, $now);
            if (($tokenLimit > 0 && $counter['tokens'] + $tokens > $tokenLimit)
                || ($costLimit > 0 && $counter['cost'] + $costMicros > $costLimit)) {
                throw new AiException('组织 AI 配额不足', 'AI_QUOTA_EXCEEDED');
            }
            $leaseId = (string) $this->ids->next();
            $this->connection->insert('sand_ai_quota_lease', [
                'lease_id' => $leaseId,
                'org_id' => $orgId,
                'period_month' => $period,
                'reserved_tokens' => $tokens,
                'reserved_cost_micros' => $costMicros,
                'expire_time' => $this->timeString($now->modify('+' . $leaseSeconds . ' seconds')),
                'create_time' => $this->timeString($now),
            ]);
            $this->connection->executeStatement(
                'UPDATE sand_ai_quota SET used_tokens = used_tokens + :tokens,'
                . ' used_cost_micros = used_cost_micros + :cost, update_time = :time'
                . ' WHERE org_id = :org AND period_month = :period',
                [
                    'tokens' => $tokens,
                    'cost' => $costMicros,
                    'time' => $this->timeString($now),
                    'org' => $orgId,
                    'period' => $period,
                ],
            );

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
                'SELECT reserved_tokens, reserved_cost_micros FROM sand_ai_quota_lease'
                . ' WHERE lease_id = :lease AND org_id = :org AND period_month = :period FOR UPDATE',
                ['lease' => $lease->leaseId, 'org' => $lease->orgId, 'period' => $lease->period],
            );
            if ($row === false) {
                throw new AiException('AI 配额预留凭据不存在', 'AI_QUOTA_LEASE');
            }
            $reservedTokens = $this->intValue($row['reserved_tokens'] ?? null);
            $reservedCost = $this->intValue($row['reserved_cost_micros'] ?? null);
            $this->connection->delete('sand_ai_quota_lease', ['lease_id' => $lease->leaseId]);
            $this->connection->executeStatement(
                'UPDATE sand_ai_quota SET used_tokens = used_tokens + :tokens,'
                . ' used_cost_micros = used_cost_micros + :cost, update_time = :time'
                . ' WHERE org_id = :org AND period_month = :period',
                [
                    'tokens' => $consumedTokens - $reservedTokens,
                    'cost' => $consumedCostMicros - $reservedCost,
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
            $now = $this->clock->now();
            $this->lockCounter($lease->orgId, $lease->period, $now);
            $row = $this->connection->fetchAssociative(
                'SELECT reserved_tokens, reserved_cost_micros FROM sand_ai_quota_lease'
                . ' WHERE lease_id = :lease AND org_id = :org AND period_month = :period FOR UPDATE',
                ['lease' => $lease->leaseId, 'org' => $lease->orgId, 'period' => $lease->period],
            );
            if ($row === false) {
                return null;
            }
            $this->connection->delete('sand_ai_quota_lease', ['lease_id' => $lease->leaseId]);
            $this->connection->executeStatement(
                'UPDATE sand_ai_quota SET used_tokens = used_tokens - :tokens,'
                . ' used_cost_micros = used_cost_micros - :cost, update_time = :time'
                . ' WHERE org_id = :org AND period_month = :period',
                [
                    'tokens' => $this->intValue($row['reserved_tokens'] ?? null),
                    'cost' => $this->intValue($row['reserved_cost_micros'] ?? null),
                    'time' => $this->timeString($now),
                    'org' => $lease->orgId,
                    'period' => $lease->period,
                ],
            );

            return null;
        });
    }

    /** 过期 lease 只可能来自崩溃中断；清理时在同一计数锁内退还未结算预留。 */
    public function pruneExpired(): int
    {
        return $this->connection->transactional(function (): int {
            $now = $this->clock->now();
            $rows = $this->connection->fetchAllAssociative(
                'SELECT lease_id, org_id, period_month, reserved_tokens, reserved_cost_micros FROM sand_ai_quota_lease'
                . ' WHERE expire_time < :now ORDER BY lease_id LIMIT 500',
                ['now' => $this->timeString($now)],
            );
            $count = 0;
            foreach ($rows as $row) {
                $orgId = $this->intValue($row['org_id'] ?? null);
                $period = is_string($row['period_month'] ?? null) ? $row['period_month'] : '';
                $leaseId = is_string($row['lease_id'] ?? null) ? $row['lease_id'] : '';
                if ($orgId <= 0 || $period === '' || $leaseId === '') {
                    continue;
                }
                $this->lockCounter($orgId, $period, $now);
                $deleted = $this->connection->executeStatement(
                    'DELETE FROM sand_ai_quota_lease WHERE lease_id = :lease',
                    ['lease' => $leaseId],
                );
                if ($deleted !== 1) {
                    continue;
                }
                $this->connection->executeStatement(
                    'UPDATE sand_ai_quota SET used_tokens = GREATEST(0, used_tokens - :tokens),'
                    . ' used_cost_micros = GREATEST(0, used_cost_micros - :cost), update_time = :time'
                    . ' WHERE org_id = :org AND period_month = :period',
                    [
                        'tokens' => $this->intValue($row['reserved_tokens'] ?? null),
                        'cost' => $this->intValue($row['reserved_cost_micros'] ?? null),
                        'time' => $this->timeString($now),
                        'org' => $orgId,
                        'period' => $period,
                    ],
                );
                $count++;
            }

            return $count;
        });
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
