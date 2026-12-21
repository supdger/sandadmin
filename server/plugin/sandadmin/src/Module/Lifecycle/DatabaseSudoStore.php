<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * 基于 sand_system_cache 的双库二次验证存储。
 * 使用 32 字节 SHA-256 命名空间摘要作为 cache_key，消费动作在事务内 FOR UPDATE 原子执行。
 */
final class DatabaseSudoStore implements SudoStore
{
    private const CHALLENGE_PREFIX = 'sudo:challenge:';

    private const APPROVAL_PREFIX = 'sudo:approval:';

    private ?SqlDialect $dialect = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function saveChallenge(string $challengeId, array $record, \DateTimeImmutable $expiresAt): void
    {
        $this->putRecord(self::CHALLENGE_PREFIX . $challengeId, $record, $expiresAt);
    }

    public function findChallenge(string $challengeId): ?array
    {
        return $this->getRecord(self::CHALLENGE_PREFIX . $challengeId);
    }

    public function consumeChallenge(string $challengeId, \DateTimeImmutable $consumedAt): bool
    {
        return $this->markConsumed(self::CHALLENGE_PREFIX . $challengeId, $consumedAt);
    }

    public function saveApproval(string $tokenHash, array $record, \DateTimeImmutable $expiresAt): void
    {
        $this->putRecord(self::APPROVAL_PREFIX . $tokenHash, $record, $expiresAt);
    }

    public function findApproval(string $tokenHash): ?array
    {
        return $this->getRecord(self::APPROVAL_PREFIX . $tokenHash);
    }

    public function consumeApproval(string $tokenHash, \DateTimeImmutable $consumedAt): bool
    {
        return $this->markConsumed(self::APPROVAL_PREFIX . $tokenHash, $consumedAt);
    }

    /** @param array<string, mixed> $record */
    private function putRecord(string $logicalKey, array $record, \DateTimeImmutable $expiresAt): void
    {
        $dialect = $this->resolveDialect();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expire = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
        if ($expire <= $now) {
            $expire = $now->modify('+1 second');
        }
        $keyDigest = hash('sha256', $logicalKey, true);
        $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $nowText = $this->formatTime($now);
        $expireText = $this->formatTime($expire);
        $upsert = $dialect->upsertClause(
            ['cache_key'],
            [
                'payload' => null,
                'expire_time' => null,
                'update_time' => null,
            ],
        );

        $this->connection->executeStatement(
            'INSERT INTO sand_system_cache (id, cache_key, payload, expire_time, create_time, update_time)'
            . ' VALUES (:id, :cache_key, :payload, :expire_time, :create_time, :update_time) ' . $upsert,
            [
                'id' => SnowflakeRuntime::next(),
                'cache_key' => $keyDigest,
                'payload' => $encoded,
                'expire_time' => $expireText,
                'create_time' => $nowText,
                'update_time' => $nowText,
            ],
            [
                'cache_key' => ParameterType::BINARY,
                'payload' => ParameterType::BINARY,
            ],
        );
    }

    /** @return array<string, mixed>|null */
    private function getRecord(string $logicalKey): ?array
    {
        $keyDigest = hash('sha256', $logicalKey, true);
        $row = $this->connection->executeQuery(
            'SELECT payload FROM sand_system_cache WHERE cache_key = :cache_key LIMIT 1',
            ['cache_key' => $keyDigest],
            ['cache_key' => ParameterType::BINARY],
        )->fetchAssociative();
        if (!is_array($row)) {
            return null;
        }

        return $this->decodePayload($row['payload'] ?? null);
    }

    private function markConsumed(string $logicalKey, \DateTimeImmutable $consumedAt): bool
    {
        $keyDigest = hash('sha256', $logicalKey, true);

        return $this->connection->transactional(function () use ($keyDigest, $consumedAt): bool {
            $row = $this->connection->executeQuery(
                'SELECT payload, expire_time FROM sand_system_cache WHERE cache_key = :cache_key FOR UPDATE',
                ['cache_key' => $keyDigest],
                ['cache_key' => ParameterType::BINARY],
            )->fetchAssociative();
            if (!is_array($row)) {
                return false;
            }
            $record = $this->decodePayload($row['payload'] ?? null);
            if ($record === null || ($record['consumed_at'] ?? null) !== null) {
                return false;
            }
            $record['consumed_at'] = $consumedAt->format(DATE_ATOM);
            $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $now = $consumedAt->setTimezone(new \DateTimeZone('UTC'));
            // 保留已消费记录一段时间以便重复提交返回 409 SUDO_CHALLENGE_CONSUMED
            $keepUntil = $now->modify('+10 minutes');
            $this->connection->executeStatement(
                'UPDATE sand_system_cache SET payload = :payload, expire_time = :expire_time, update_time = :update_time'
                . ' WHERE cache_key = :cache_key',
                [
                    'payload' => $encoded,
                    'expire_time' => $this->formatTime($keepUntil),
                    'update_time' => $this->formatTime($now),
                    'cache_key' => $keyDigest,
                ],
                [
                    'payload' => ParameterType::BINARY,
                    'cache_key' => ParameterType::BINARY,
                ],
            );

            return true;
        });
    }

    /** @return array<string, mixed>|null */
    private function decodePayload(mixed $raw): ?array
    {
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw);
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function resolveDialect(): SqlDialect
    {
        if ($this->dialect === null) {
            $this->dialect = SqlDialect::fromConnection($this->connection);
        }

        return $this->dialect;
    }

    private function formatTime(\DateTimeImmutable $time): string
    {
        $utc = $time->setTimezone(new \DateTimeZone('UTC'));
        if ($this->resolveDialect()->isMysql()) {
            return $utc->format('Y-m-d H:i:s.v');
        }

        return $utc->format('Y-m-d H:i:s.vP');
    }
}
