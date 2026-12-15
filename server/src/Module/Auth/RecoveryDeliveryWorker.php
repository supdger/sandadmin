<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgSql;
use Workerman\Timer;

/**
 * 找回投递专用进程：SMTP/短信网关的阻塞网络 I/O 不进入 HTTP worker。
 * 只按固定周期小批量读取持久出箱；崩溃后 sending 行超时回到 pending，重启继续重试。
 */
final class RecoveryDeliveryWorker
{
    private const BATCH_LIMIT = 20;
    private const MAX_ATTEMPTS = 5;
    private const STALE_SENDING_SECONDS = 120;
    private const CANCEL_LIMIT = 100;

    /** @var array<string, PasswordResetDelivery> */
    private array $deliveries = [];

    private readonly ?RecoveryQueueCipher $cipher;

    /** @param list<PasswordResetDelivery>|null $deliveries */
    public function __construct(
        ?array $deliveries = null,
        ?RecoveryQueueCipher $cipher = null,
        private readonly ?Connection $connection = null,
    ) {
        $this->cipher = $cipher ?? RecoveryQueueCipher::fromEnvironment();
        foreach ($deliveries ?? [EmailResetDelivery::fromConfig(), WebhookSmsDelivery::fromConfig()] as $delivery) {
            if ($delivery->available()) {
                $this->deliveries[$delivery->channel()] = $delivery;
            }
        }
    }

    public function onWorkerStart(object $worker): void
    {
        if ($this->deliveries === [] || $this->cipher === null) {
            return;
        }
        Timer::add(1.0, function (): void {
            $this->tickSafely();
        });
    }

    public function tickSafely(): void
    {
        try {
            $this->processBatch();
            $this->purgeFinished(100);
        } catch (\Throwable $error) {
            error_log('找回投递异常 ' . $error::class);
        }
    }

    /** 处理一批到期出箱行，返回实际抢到的行数。 */
    public function processBatch(int $limit = self::BATCH_LIMIT): int
    {
        $connection = $this->dbal();
        if ($connection === null || $this->cipher === null) {
            return 0;
        }
        $limit = max(1, min(100, $limit));
        $this->recoverStaleSending($connection);
        $this->cancelUndeliverable($connection);
        $requests = $this->processRequests($connection, $limit);
        $rows = $connection->fetchAllAssociative(
            'SELECT o.id, o.channel, o.payload_envelope FROM sand_system_recovery_outbox o'
            . ' JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id'
            . ' JOIN sand_system_user u ON u.id = t.user_id'
            . ' WHERE o.state = \'pending\' AND o.next_retry_time <= CURRENT_TIMESTAMP'
            . ' AND t.used_time IS NULL AND t.revoked_time IS NULL AND t.expire_time > CURRENT_TIMESTAMP'
            . ' AND t.contact_version = u.contact_version AND u.status = 1 AND u.delete_time IS NULL'
            . ' ORDER BY o.id LIMIT ' . $limit,
        );
        $processed = 0;
        foreach ($rows as $row) {
            $outboxId = OrgSql::int($row['id'] ?? null);
            if ($outboxId <= 0) {
                continue;
            }
            $claimed = $connection->executeStatement(
                'UPDATE sand_system_recovery_outbox SET state = \'sending\','
                . ' attempt_count = attempt_count + 1, update_time = CURRENT_TIMESTAMP'
                . ' WHERE id = :id AND state = \'pending\'',
                ['id' => $outboxId],
            );
            if ($claimed !== 1) {
                continue;
            }
            $processed++;
            $envelope = OrgSql::str($row['payload_envelope'] ?? null);
            $payload = $this->cipher->open($envelope);
            $channel = OrgSql::str($row['channel'] ?? null);
            $delivery = $payload === null ? null : ($this->deliveries[$payload['channel']] ?? null);
            if ($payload === null || $payload['channel'] !== $channel || $payload['proof'] === ''
                || !$delivery instanceof PasswordResetDelivery || !$delivery->available()) {
                $this->markFailed($connection, $outboxId);
                continue;
            }
            try {
                $delivery->sendResetProof($payload['target'], $payload['proof']);
            } catch (\Throwable) {
                $this->markRetry($connection, $outboxId);
                continue;
            }
            try {
                $connection->executeStatement(
                    'UPDATE sand_system_recovery_outbox SET state = \'sent\', sent_time = CURRENT_TIMESTAMP,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE id = :id AND state = \'sending\'',
                    ['id' => $outboxId],
                );
            } catch (\Throwable $error) {
                // 下游已经投递成功；记账失败只保留 sending 供人工/租约核对，
                // 不能落入投递失败分支而按重试再次发短信。
                error_log('找回投递成功记账失败 ' . $error::class);
            }
        }

        return $processed + $requests;
    }

    /** 先把加密申请解析成票据与投递行；账号是否存在只在 worker 内分支，不外露到请求时序。 */
    public function processRequests(Connection $connection, int $limit = self::BATCH_LIMIT): int
    {
        if ($this->cipher === null) {
            return 0;
        }
        $limit = max(1, min(100, $limit));
        $rows = $connection->fetchAllAssociative(
            "SELECT id, channel, payload_envelope FROM sand_system_recovery_outbox"
            . " WHERE state = 'pending' AND ticket_id IS NULL AND next_retry_time <= CURRENT_TIMESTAMP"
            . ' ORDER BY id LIMIT ' . $limit,
        );
        $processed = 0;
        foreach ($rows as $row) {
            $outboxId = OrgSql::int($row['id'] ?? null);
            if ($outboxId <= 0) {
                continue;
            }
            $claimed = $connection->executeStatement(
                "UPDATE sand_system_recovery_outbox SET state = 'sending',"
                . " attempt_count = attempt_count + 1, update_time = CURRENT_TIMESTAMP"
                . " WHERE id = :id AND state = 'pending' AND ticket_id IS NULL",
                ['id' => $outboxId],
            );
            if ($claimed !== 1) {
                continue;
            }
            $processed++;
            $envelope = OrgSql::str($row['payload_envelope'] ?? null);
            $payload = $this->cipher->open($envelope);
            $channel = OrgSql::str($row['channel'] ?? null);
            $account = $payload === null ? '' : $payload['target'];
            if ($payload === null || $payload['channel'] !== $channel || $payload['proof'] !== '' || strlen($account) > 128) {
                $this->markCancelled($connection, $outboxId);
                continue;
            }
            try {
                $service = new PasswordRecoveryService(
                    $connection,
                    array_values($this->deliveries),
                    new NoopSecondFactor(),
                    $this->cipher,
                );
                $proofQueued = $service->processProof($account, $channel, null, $outboxId);
            } catch (\Throwable) {
                $this->markRetry($connection, $outboxId);
                continue;
            }
            if (!$proofQueued) {
                try {
                    $this->markCancelled($connection, $outboxId);
                } catch (\Throwable $error) {
                    error_log('找回申请解析记账失败 ' . $error::class);
                }
            }
        }

        return $processed;
    }

    /** 已完成、失败或取消的出箱行按小批量清除；票据侧过期/已用行也按小批量清除。 */
    public function purgeFinished(int $limit = 100): int
    {
        $connection = $this->dbal();
        if ($connection === null) {
            return 0;
        }
        $limit = max(1, min(500, $limit));
        $dialect = SqlDialect::fromConnection($connection);
        $cutoff = $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->sub(new \DateInterval('P1D')));
        $outboxIds = $connection->fetchFirstColumn(
            'SELECT id FROM sand_system_recovery_outbox WHERE state IN (\'sent\', \'failed\', \'cancelled\')'
            . ' AND update_time < :cutoff ORDER BY id LIMIT ' . $limit,
            ['cutoff' => $cutoff],
        );
        $removed = $this->deleteIds($connection, 'sand_system_recovery_outbox', $outboxIds);
        $ticketIds = $connection->fetchFirstColumn(
            'SELECT id FROM sand_system_recovery_ticket'
            . ' WHERE expire_time < :cutoff OR used_time < :used_cutoff OR revoked_time < :revoked_cutoff'
            . ' ORDER BY id LIMIT ' . $limit,
            ['cutoff' => $cutoff, 'used_cutoff' => $cutoff, 'revoked_cutoff' => $cutoff],
        );

        return $removed + $this->deleteIds($connection, 'sand_system_recovery_ticket', $ticketIds);
    }

    /** 票据已过期、核销、吊销或联系方式失效的行不再投递，立即让出活跃队列容量。 */
    private function cancelUndeliverable(Connection $connection): void
    {
        $rows = $connection->fetchFirstColumn(
            'SELECT o.id FROM sand_system_recovery_outbox o'
            . ' JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id'
            . ' JOIN sand_system_user u ON u.id = t.user_id'
            . " WHERE o.state IN ('pending', 'sending')"
            . ' AND (t.used_time IS NOT NULL OR t.revoked_time IS NOT NULL'
            . ' OR t.expire_time <= CURRENT_TIMESTAMP OR t.contact_version <> u.contact_version'
            . ' OR u.status <> 1 OR u.delete_time IS NOT NULL)'
            . ' ORDER BY o.id LIMIT ' . self::CANCEL_LIMIT,
        );
        $ids = [];
        foreach ($rows as $rowId) {
            $value = OrgSql::int($rowId);
            if ($value > 0) {
                $ids[] = $value;
            }
        }
        if ($ids === []) {
            return;
        }
        $connection->executeStatement(
            "UPDATE sand_system_recovery_outbox SET state = 'cancelled', update_time = CURRENT_TIMESTAMP"
            . " WHERE state IN ('pending', 'sending') AND id IN (" . implode(',', $ids) . ')',
        );
    }

    /** 进程重启不能丢 sending 行：超过租约未完成的行回到 pending，由下一轮重新投递。 */
    private function recoverStaleSending(Connection $connection): void
    {
        $dialect = SqlDialect::fromConnection($connection);
        $staleBefore = $dialect->formatTime(
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->sub(new \DateInterval('PT' . self::STALE_SENDING_SECONDS . 'S')),
        );
        $connection->executeStatement(
            'UPDATE sand_system_recovery_outbox SET state = \'pending\', update_time = CURRENT_TIMESTAMP'
            . ' WHERE state = \'sending\' AND update_time < :stale_before',
            ['stale_before' => $staleBefore],
        );
    }

    private function markRetry(Connection $connection, int $outboxId): void
    {
        $attempts = OrgSql::int($connection->fetchOne(
            'SELECT attempt_count FROM sand_system_recovery_outbox WHERE id = ?',
            [$outboxId],
        ));
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->markFailed($connection, $outboxId);
            return;
        }
        $seconds = min(300, 5 * (2 ** max(0, $attempts - 1)));
        $retryAt = SqlDialect::fromConnection($connection)->formatTime(
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->add(new \DateInterval('PT' . $seconds . 'S')),
        );
        $connection->executeStatement(
            'UPDATE sand_system_recovery_outbox SET state = \'pending\', next_retry_time = :retry_at,'
            . ' update_time = CURRENT_TIMESTAMP WHERE id = :id AND state = \'sending\'',
            ['retry_at' => $retryAt, 'id' => $outboxId],
        );
    }

    private function markCancelled(Connection $connection, int $outboxId): void
    {
        $connection->executeStatement(
            "UPDATE sand_system_recovery_outbox SET state = 'cancelled', update_time = CURRENT_TIMESTAMP"
            . " WHERE id = :id AND state IN ('pending', 'sending')",
            ['id' => $outboxId],
        );
    }

    private function markFailed(Connection $connection, int $outboxId): void
    {
        $connection->executeStatement(
            'UPDATE sand_system_recovery_outbox SET state = \'failed\', update_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND state IN (\'pending\', \'sending\')',
            ['id' => $outboxId],
        );
    }

    /** @param list<mixed> $ids */
    private function deleteIds(Connection $connection, string $table, array $ids): int
    {
        $values = [];
        foreach ($ids as $id) {
            $value = OrgSql::int($id);
            if ($value > 0) {
                $values[] = $value;
            }
        }
        if ($values === []) {
            return 0;
        }

        return OrgSql::int($connection->executeStatement(
            'DELETE FROM ' . $table . ' WHERE id IN (' . implode(',', $values) . ')',
        ));
    }

    private function dbal(): ?Connection
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            return null;
        }
        $database->beginUse();

        return $database->dbal();
    }
}
