<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;

/**
 * 主库持久写后读粘滞。标记必须与候选业务写处在同一事务；确认只在提交后进行，
 * 令牌不匹配的旧确认不会缩短后续写的窗口。
 */
final class WriteStickiness
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RoutingDialect $dialect,
        private readonly string $deploymentDomain,
        private readonly string $logicalName,
        private readonly int $windowSeconds,
        private readonly string $table = 'sand_system_db_sticky',
    ) {
        if ($deploymentDomain === '' || strlen($deploymentDomain) > 128) {
            throw new \InvalidArgumentException('部署域非法');
        }
        if ($windowSeconds < 5 || $windowSeconds > 120) {
            throw new \InvalidArgumentException('粘滞窗口非法');
        }
    }

    public static function disabled(): self
    {
        throw new \LogicException('未配置副本时不需要粘滞服务');
    }

    public function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** 在业务事务内写入或刷新 NULL 到期标记。$token 是 16 字节随机值的 hex。 */
    public function markInTransaction(VerifiedDatabaseSubject $subject, string $token): void
    {
        $this->assertToken($token);
        $id = $this->subjectId($subject);
        $idSql = $this->dialect->binaryHex(':sticky_id');
        $tokenSql = $this->dialect->binaryHex(':write_token');
        $now = $this->dialect->currentTime();
        if ($this->dialect->isMysql()) {
            $sql = 'INSERT INTO ' . $this->table . ' (id, write_token, expire_time, create_time, update_time, delete_time)'
                . ' VALUES (' . $idSql . ', ' . $tokenSql . ', NULL, ' . $now . ', ' . $now . ', NULL)'
                . ' ON DUPLICATE KEY UPDATE write_token = VALUES(write_token), expire_time = NULL, update_time = VALUES(update_time)';
        } else {
            $sql = 'INSERT INTO ' . $this->table . ' (id, write_token, expire_time, create_time, update_time, delete_time)'
                . ' VALUES (' . $idSql . ', ' . $tokenSql . ', NULL, ' . $now . ', ' . $now . ', NULL)'
                . ' ON CONFLICT (id) DO UPDATE SET write_token = EXCLUDED.write_token, expire_time = NULL, update_time = EXCLUDED.update_time';
        }
        $this->connection->executeStatement($sql, ['sticky_id' => $id, 'write_token' => $token]);
    }

    /** 提交确认后才延期；回滚、回包丢失或主体不可验证时保持 pinned。 */
    public function confirm(VerifiedDatabaseSubject $subject, string $token): void
    {
        $this->assertToken($token);
        $now = $this->dialect->currentTime();
        $sql = 'UPDATE ' . $this->table . ' SET expire_time = ' . $now . ' + ' . $this->dialect->intervalSeconds($this->windowSeconds)
            . ', update_time = ' . $now
            . ' WHERE id = ' . $this->dialect->binaryHex(':sticky_id')
            . ' AND write_token = ' . $this->dialect->binaryHex(':write_token')
            . ' AND expire_time IS NULL AND delete_time IS NULL';
        $this->connection->executeStatement($sql, [
            'sticky_id' => $this->subjectId($subject),
            'write_token' => $token,
        ]);
    }

    /** 无标记或确认到期才可走副本；NULL、未到期、读取失败都由调用方保守走主。 */
    public function allowsReplica(VerifiedDatabaseSubject $subject): bool
    {
        $now = $this->dialect->currentTime();
        $value = $this->connection->fetchOne(
            'SELECT CASE WHEN expire_time IS NULL THEN 0 WHEN expire_time <= ' . $now . ' THEN 1 ELSE 0 END'
            . ' FROM ' . $this->table . ' WHERE id = ' . $this->dialect->binaryHex(':sticky_id') . ' AND delete_time IS NULL',
            ['sticky_id' => $this->subjectId($subject)],
        );
        if ($value === false || $value === null) {
            return true;
        }

        return $value === 1 || $value === '1';
    }

    /** 保守补确认和硬删到期行；一批最多 $limit 行，供 30 秒清理周期调用。 */
    public function cleanup(int $limit = 200): int
    {
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('粘滞清理批量必须在 1 到 200 之间');
        }
        $idHex = $this->dialect->isMysql() ? 'HEX(id)' : "encode(id, 'hex')";
        $tokenHex = $this->dialect->isMysql() ? 'HEX(write_token)' : "encode(write_token, 'hex')";
        $rows = $this->connection->fetchAllAssociative(
            'SELECT ' . $idHex . ' AS id_hex, ' . $tokenHex . ' AS token_hex, expire_time FROM ' . $this->table
            . ' WHERE delete_time IS NULL ORDER BY expire_time, id LIMIT ' . $limit,
        );
        $now = $this->dialect->currentTime();
        $affected = 0;
        foreach ($rows as $row) {
            $idRaw = $row['id_hex'] ?? null;
            $tokenRaw = $row['token_hex'] ?? null;
            $id = strtolower(is_string($idRaw) ? $idRaw : '');
            $token = strtolower(is_string($tokenRaw) ? $tokenRaw : '');
            if (preg_match('/^[0-9a-f]{64}$/', $id) !== 1 || preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
                continue;
            }
            $params = ['sticky_id' => $id, 'write_token' => $token];
            if (($row['expire_time'] ?? null) === null) {
                $affected += (int) $this->connection->executeStatement(
                    'UPDATE ' . $this->table . ' SET expire_time = ' . $now . ' + ' . $this->dialect->intervalSeconds($this->windowSeconds)
                    . ', update_time = ' . $now . ' WHERE id = ' . $this->dialect->binaryHex(':sticky_id')
                    . ' AND write_token = ' . $this->dialect->binaryHex(':write_token') . ' AND expire_time IS NULL',
                    $params,
                );
                continue;
            }
            $affected += (int) $this->connection->executeStatement(
                'DELETE FROM ' . $this->table . ' WHERE id = ' . $this->dialect->binaryHex(':sticky_id')
                . ' AND write_token = ' . $this->dialect->binaryHex(':write_token')
                . ' AND expire_time IS NOT NULL AND expire_time <= ' . $now,
                $params,
            );
        }

        return $affected;
    }

    public function subjectId(VerifiedDatabaseSubject $subject): string
    {
        return hash('sha256', self::lengthPrefix($this->deploymentDomain) . self::lengthPrefix($this->logicalName) . self::lengthPrefix($subject->subjectKey));
    }

    private static function lengthPrefix(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }

    private function assertToken(string $token): void
    {
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            throw new \InvalidArgumentException('写确认令牌必须是 16 字节随机值的十六进制');
        }
    }
}
