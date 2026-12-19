<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Idempotency;

use Sandadmin\Domain\Idempotency\IdempotencyConflict;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/**
 * sand_system_idempotency_key 的 PDO 实现（api-conventions §8）。
 * 表结构只由 0001 基线迁移创建，本类不做任何 DDL；
 * 新行 expire_time 按 retentionHours 计算；清理兜底只删除 expire_time 已到期
 * 且 create_time 满 72 小时的行，升级前按 24 小时写入的行因此保留到创建满 72 小时。
 * 存储故障抛 RuntimeException，由上层统一转 500，不属于业务错误。
 */
final class PdoIdempotencyStore implements IdempotencyStore
{
    private const USER_KEY_INDEX = 'uk_sand_system_idempotency_key_user_key';

    private readonly SqlDialect $dialect;

    private ?LegacyIdPolicy $idPolicy = null;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly int $retentionHours = IdempotencyStore::DEFAULT_RETENTION_HOURS,
    ) {
        if ($retentionHours < IdempotencyStore::MIN_RETENTION_HOURS) {
            throw new \InvalidArgumentException('幂等留存时间不能低于 72 小时');
        }
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    /** @return array{request_hash: string, response: array<array-key, mixed>|\stdClass|string|int|float|bool|null}|null */
    public function findActive(int $userId, string $key): ?array
    {
        $keyColumn = $this->dialect->identifier('key');
        try {
            $delete = $this->pdo->prepare(
                'DELETE FROM sand_system_idempotency_key'
                . ' WHERE user_id = :user_id AND ' . $keyColumn . ' = :key'
                . ' AND expire_time <= CURRENT_TIMESTAMP'
                . ' AND create_time <= CURRENT_TIMESTAMP - '
                . $this->dialect->intervalExpression(IdempotencyStore::MIN_RETENTION_HOURS, 'hours')
            );
            $delete->execute(['user_id' => $userId, 'key' => $key]);

            $statement = $this->pdo->prepare(
                'SELECT request_hash, response FROM sand_system_idempotency_key'
                . ' WHERE user_id = :user_id AND ' . $keyColumn . ' = :key'
            );
            $statement->execute(['user_id' => $userId, 'key' => $key]);
            $row = $statement->fetch();
        } catch (\Throwable $error) {
            throw new \RuntimeException('幂等记录读取失败', 0, $error);
        }
        if (!is_array($row)) {
            return null;
        }
        $hash = $row['request_hash'] ?? null;
        if (!is_string($hash)) {
            throw new \RuntimeException('幂等记录损坏');
        }
        return ['request_hash' => $hash, 'response' => $this->decodeResponse($row['response'] ?? null)];
    }

    public function record(int $userId, string $key, string $requestHash, mixed $response): void
    {
        try {
            $encoded = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new \RuntimeException('幂等结果序列化失败', 0, $error);
        }
        try {
            $keyColumn = $this->dialect->identifier('key');
            $params = [
                'user_id' => $userId,
                'key' => $key,
                'request_hash' => $requestHash,
                'response' => $encoded,
            ];
            $idColumn = '';
            $idValue = '';
            if ($this->resolveIdPolicy()->useExplicitId(LegacyIdPolicy::TABLE_IDEMPOTENCY_KEY, 'Sandadmin\\Infra\\Idempotency\\PdoIdempotencyStore::record')) {
                $params['id'] = $this->resolveIdPolicy()->nextFor(LegacyIdPolicy::TABLE_IDEMPOTENCY_KEY, 'Sandadmin\\Infra\\Idempotency\\PdoIdempotencyStore::record');
                $idColumn = 'id, ';
                $idValue = ':id, ';
            }
            $statement = $this->pdo->prepare(
                'INSERT INTO sand_system_idempotency_key ('
                . ' ' . $idColumn . 'user_id, ' . $keyColumn . ', request_hash, response, expire_time'
                . ' ) VALUES ('
                . ' ' . $idValue . ':user_id, :key, :request_hash, ' . $this->dialect->jsonParameter(':response') . ','
                . ' CURRENT_TIMESTAMP + ' . $this->dialect->intervalExpression($this->retentionHours, 'hour')
                . ' )'
            );
            $statement->execute($params);
        } catch (\PDOException $error) {
            if (str_contains($error->getMessage(), self::USER_KEY_INDEX) || $this->isMysqlDuplicate($error)) {
                throw new IdempotencyConflict('幂等键已被占用', 0, $error);
            }
            throw new \RuntimeException('幂等记录写入失败', 0, $error);
        } catch (\Throwable $error) {
            throw new \RuntimeException('幂等记录写入失败', 0, $error);
        }
    }

    public function replaceResponse(int $userId, string $key, string $requestHash, mixed $response): void
    {
        try {
            $encoded = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new \RuntimeException('幂等结果序列化失败', 0, $error);
        }
        try {
            $keyColumn = $this->dialect->identifier('key');
            $statement = $this->pdo->prepare(
                'UPDATE sand_system_idempotency_key SET response = ' . $this->dialect->jsonParameter(':response')
                . ' WHERE user_id = :user_id AND ' . $keyColumn . ' = :key AND request_hash = :request_hash'
            );
            $statement->execute(['user_id' => $userId, 'key' => $key, 'request_hash' => $requestHash, 'response' => $encoded]);
        } catch (\Throwable $error) {
            throw new \RuntimeException('幂等记录更新失败', 0, $error);
        }
        if ($statement->rowCount() !== 1) {
            $check = $this->pdo->prepare(
                'SELECT request_hash FROM sand_system_idempotency_key WHERE user_id = :user_id AND ' . $keyColumn . ' = :key'
            );
            $check->execute(['user_id' => $userId, 'key' => $key]);
            if ($check->fetchColumn() !== $requestHash) {
                throw new \RuntimeException('幂等记录更新失败');
            }
        }
    }

    private function resolveIdPolicy(): LegacyIdPolicy
    {
        return $this->idPolicy ??= LegacyIdPolicy::current();
    }

    /** @return array<array-key, mixed>|\stdClass|string|int|float|bool|null */
    private function decodeResponse(mixed $raw): mixed
    {
        if (is_array($raw) || $raw instanceof \stdClass || is_int($raw) || is_float($raw) || is_bool($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        /** @var array<array-key, mixed>|\stdClass|string|int|float|bool|null $decoded */
        $decoded = json_decode($raw, false);
        if ($decoded !== null || $raw === 'null') {
            return $decoded;
        }

        return null;
    }

    private function isMysqlDuplicate(\PDOException $error): bool
    {
        if ((string) $error->getCode() !== '23000') {
            return false;
        }
        $errorParts = $error->errorInfo;
        if (!is_array($errorParts)) {
            return false;
        }

        return ($errorParts[1] ?? null) === 1062 || ($errorParts[1] ?? null) === '1062';
    }
}
