<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\controller;

use Doctrine\DBAL\Connection;
use plugin\lvxu\app\service\LvxuException;
use Sandadmin\Domain\Idempotency\IdempotencyConflict;
use Sandadmin\Domain\Idempotency\IdempotencyStore;
use Sandadmin\Http\ApiOutcome;
use Webman\Http\Request;

/** 写接口幂等：同键同请求重放首个成功结果，同键不同内容按统一契约返回 409。 */
final class LvxuIdempotency
{
    private function __construct()
    {
    }

    /**
     * @param callable(int,string):array{status:int,body:array<string,mixed>} $work
     * @return array{status:int,body:array<string,mixed>}
     */
    public static function run(Connection $connection, IdempotencyStore $store, Request $request, int $actorId, string $requestId, callable $work): array
    {
        $key = $request->header('idempotency-key');
        if (!is_string($key) || trim($key) === '') {
            return $work($actorId, $requestId);
        }
        $key = trim($key);
        if (preg_match('/^[A-Za-z0-9._~-]{1,128}$/', $key) !== 1) {
            throw LvxuException::invalid(['idempotency_key' => ['幂等键格式不正确']]);
        }
        $requestHash = self::requestHash($request);
        $existing = $store->findActive($actorId, $key);
        if ($existing !== null) {
            return self::replayOrFail($store, $actorId, $key, $requestHash, $existing, $requestId);
        }

        $connection->beginTransaction();
        try {
            $outcome = $work($actorId, $requestId);
            if ($outcome['status'] >= 200 && $outcome['status'] < 300) {
                $store->record($actorId, $key, $requestHash, $outcome['body']['data'] ?? null);
            }
            $connection->commit();

            return $outcome;
        } catch (IdempotencyConflict) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $existing = $store->findActive($actorId, $key);

            return self::replayOrFail($store, $actorId, $key, $requestHash, $existing, $requestId);
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param array{request_hash:string,response:mixed}|null $existing
     * @return array{status:int,body:array<string,mixed>}
     */
    private static function replayOrFail(IdempotencyStore $store, int $actorId, string $key, string $requestHash, ?array $existing, string $requestId): array
    {
        unset($store, $actorId, $key);
        if ($existing === null) {
            throw new \RuntimeException('幂等记录在写入冲突后丢失');
        }
        if ($existing['request_hash'] !== $requestHash) {
            throw new LvxuException(409, 'IDEMPOTENCY_KEY_REUSED', '这个幂等键已经用于别的请求，请换一个新键');
        }
        if ($existing['response'] === null) {
            throw new \RuntimeException('幂等记录缺少首个响应快照');
        }

        return ApiOutcome::ok($existing['response'], $requestId);
    }

    private static function requestHash(Request $request): string
    {
        $encoded = json_encode(self::canonical(LvxuHttp::body($request)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw LvxuException::invalid(['body' => ['请求体不能正常编码']]);
        }

        return hash('sha256', strtoupper($request->method()) . "\n" . $request->path() . "\n" . $encoded);
    }

    /** @return mixed */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonical($item);
        }

        return $value;
    }
}
