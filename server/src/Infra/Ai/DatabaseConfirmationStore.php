<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Ai\AiConfirmationStore;
use Sandadmin\Domain\Ai\AiIdIssuer;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\Clock;

/** 候选表 sand_ai_confirmation 的一次性核销账本；DELETE 影响行数就是原子核销结果。 */
final class DatabaseConfirmationStore implements AiConfirmationStore
{
    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly AiIdIssuer $ids,
        private readonly Clock $clock,
    ) {
    }

    public function put(string $nonceHash, int $expiresAt): void
    {
        $this->assertHash($nonceHash);
        $this->connection->insert('sand_ai_confirmation', [
            'id' => $this->ids->next(),
            'nonce_hash' => $nonceHash,
            'expire_time' => $this->timeString($expiresAt),
            'create_time' => $this->timeString($this->clock->now()->getTimestamp()),
        ]);
    }

    public function consume(string $nonceHash, int $now): bool
    {
        $this->assertHash($nonceHash);
        $changed = $this->connection->executeStatement(
            'DELETE FROM sand_ai_confirmation WHERE nonce_hash = :hash AND expire_time >= :now',
            ['hash' => $nonceHash, 'now' => $this->timeString($now)],
        );

        return $changed === 1;
    }

    private function timeString(int $epoch): string
    {
        $time = (new \DateTimeImmutable('@' . $epoch))->setTimezone(new \DateTimeZone('UTC'));

        return $this->dialect()->formatTime($time);
    }

    private function assertHash(string $nonceHash): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $nonceHash) !== 1) {
            throw new \InvalidArgumentException('AI 确认 nonce 摘要格式非法');
        }
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }
}
