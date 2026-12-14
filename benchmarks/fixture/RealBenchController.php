<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Benchmarks;

use Doctrine\DBAL\Connection;
use Sandadmin\Http\JsonSuccessResponse;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use support\Request;
use Webman\Http\Response;

/** 真实库压测端点；只经环境变量显式挂出，不改变宿主业务路由。 */
final class RealBenchController
{
    private const REQUEST_ID = 'real-bench-request';

    public function readItem(Request $request, string $item_id): Response
    {
        $id = self::positiveId($item_id);
        $row = $this->connection()->fetchAssociative(
            'SELECT id, org_id, code, payload FROM sand_bench_item WHERE id = ?',
            [$id],
        );
        if ($row === false) {
            return self::jsonError(404, 'BENCH_ITEM_NOT_FOUND', '压测数据不存在');
        }

        return $this->success(['item' => $row]);
    }

    public function checkAuthz(Request $request): Response
    {
        $token = $request->cookie('sandadmin_session');
        if (!is_string($token) || trim($token) === '') {
            return self::jsonError(401, 'UNAUTHENTICATED', '未登录');
        }
        $hash = hash('sha256', trim($token));
        $user = $this->connection()->fetchAssociative(
            'SELECT u.id, u.authz_version, COUNT(rp.permission_code) AS permission_count FROM sand_system_session s'
            . ' JOIN sand_system_user u ON u.id = s.user_id'
            . ' LEFT JOIN sand_system_user_role ur ON ur.user_id = u.id'
            . ' LEFT JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . " LEFT JOIN sand_system_role_permission rp ON rp.role_id = r.id AND rp.permission_code = 'bench:item:read'"
            . ' WHERE s.token_hash = ? AND s.revoked_time IS NULL AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND u.status = 1 AND u.delete_time IS NULL'
            . ' GROUP BY u.id, u.authz_version',
            [$hash],
        );
        if ($user === false) {
            return self::jsonError(401, 'UNAUTHENTICATED', '会话无效');
        }
        $userId = (int) $user['id'];
        $allowed = (int) $user['permission_count'];
        if ($allowed < 1) {
            return self::jsonError(403, 'FORBIDDEN', '无权限');
        }

        return $this->success(['user_id' => $userId, 'authz_version' => (int) $user['authz_version'], 'allowed' => true]);
    }

    public function writeBatch(Request $request): Response
    {
        $ids = [];
        for ($index = 0; $index < 10; $index++) {
            $ids[] = SnowflakeRuntime::next();
        }
        $values = [];
        $params = [];
        foreach ($ids as $index => $id) {
            $values[] = '(?, ?, ?, ?)';
            $params[] = $id;
            $params[] = ($index % 12) + 1;
            $params[] = 'bench-batch';
            $params[] = str_repeat('x', 64);
        }
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement(
                'INSERT INTO sand_bench_write (id, org_id, batch_key, payload) VALUES ' . implode(',', $values),
                $params,
            );
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }

        return $this->success(['inserted' => count($ids), 'first_id' => (string) $ids[0]]);
    }

    public function listOrgItems(Request $request): Response
    {
        $orgId = self::positiveId((string) $request->get('org_id', '1'));
        $page = max(1, (int) $request->get('page', '1'));
        $pageSize = min(100, max(1, (int) $request->get('page_size', '20')));
        $offset = ($page - 1) * $pageSize;
        $connection = $this->connection();
        $rows = $connection->fetchAllAssociative(
            'SELECT id, org_id, code, payload, COUNT(*) OVER() AS total FROM sand_bench_item WHERE org_id = ? ORDER BY id LIMIT '
            . $pageSize . ' OFFSET ' . $offset,
            [$orgId],
        );
        $total = $rows === [] ? 0 : (int) $rows[0]['total'];

        return $this->success(['total' => $total, 'page' => $page, 'page_size' => $pageSize, 'items' => $rows]);
    }

    public function consumeOutbox(Request $request): Response
    {
        $batchSize = min(100, max(1, (int) $request->get('batch_size', '20')));
        $partitions = max(1, (int) ((string) getenv('SAND_BENCH_PARTITIONS') ?: '1'));
        $worker = \Webman\App::worker();
        $partition = ($worker === null ? getmypid() : $worker->id) % $partitions;
        $consumer = 'bench-consumer';
        $connection = $this->connection();
        $ids = [];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $ids = $this->consumeOutboxRows($connection, $batchSize, $consumer, $partition);
                break;
            } catch (\Doctrine\DBAL\Exception\DeadlockException $error) {
                if ($attempt === 3) {
                    throw $error;
                }
                usleep(random_int(1000, 5000) * $attempt);
            }
        }

        return $this->success(['consumed' => count($ids), 'consumer' => $consumer]);
    }

    /** @return list<int> */
    private function consumeOutboxRows(Connection $connection, int $batchSize, string $consumer, int $partition): array
    {
        $connection->beginTransaction();
        try {
            $rows = $connection->fetchAllAssociative(
                'SELECT id FROM sand_bench_event_outbox WHERE state = ? AND shard_id = ? ORDER BY id LIMIT '
                . $batchSize . ' FOR UPDATE SKIP LOCKED',
                ['pending', $partition],
            );
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = (int) $row['id'];
            }
            if ($ids !== []) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $params = array_merge(['consumed', $consumer], $ids);
                $connection->executeStatement(
                    'UPDATE sand_bench_event_outbox SET state = ?, consumer = ?, consumed_time = CURRENT_TIMESTAMP WHERE id IN (' . $marks . ')',
                    $params,
                );
            }
            $connection->commit();

            return $ids;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    public function readCache(Request $request): Response
    {
        $id = self::positiveId((string) $request->get('item_id', '1'));
        $key = 'sandbench:read:item:' . $id;
        $redisState = 'hit';
        $encoded = null;
        try {
            $value = \support\Redis::get($key);
            if (is_string($value) && $value !== '') {
                $encoded = $value;
            } else {
                $row = $this->connection()->fetchAssociative('SELECT id, org_id, code, payload FROM sand_bench_item WHERE id = ?', [$id]);
                if ($row === false) {
                    return self::jsonError(404, 'BENCH_ITEM_NOT_FOUND', '压测数据不存在');
                }
                $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                \support\Redis::setex($key, 60, $encoded);
                $redisState = 'miss';
            }
        } catch (\Throwable) {
            $row = $this->connection()->fetchAssociative('SELECT id, org_id, code, payload FROM sand_bench_item WHERE id = ?', [$id]);
            if ($row === false) {
                return self::jsonError(404, 'BENCH_ITEM_NOT_FOUND', '压测数据不存在');
            }
            $encoded = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $redisState = 'fallback';
        }
        $decoded = json_decode($encoded, true);

        return $this->success(['cache_state' => $redisState, 'item' => is_array($decoded) ? $decoded : null]);
    }

    private function connection(): Connection
    {
        $database = ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            throw new \RuntimeException('真实库压测缺少数据库配置');
        }

        return $database->dbal();
    }

    /** @param array<string, mixed> $payload */
    private function success(array $payload): Response
    {
        return (new JsonSuccessResponse())->fromPayload($payload, self::REQUEST_ID);
    }

    private static function positiveId(string $value): int
    {
        if (preg_match('/^\d+$/', $value) !== 1) {
            return 1;
        }
        $id = (int) $value;

        return $id > 0 ? $id : 1;
    }

    private static function jsonError(int $status, string $code, string $message): Response
    {
        $encoded = json_encode([
            'code' => $code,
            'message' => $message,
            'fields' => new \stdClass(),
            'request_id' => self::REQUEST_ID,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $encoded);
    }
}
