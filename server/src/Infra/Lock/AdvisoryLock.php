<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * 同会话咨询锁：host.cache.prepare 的诊断短操作专用。
 * PG pg_try_advisory_lock / MySQL GET_LOCK(name,0)，取得、执行、释放
 * 都在同一物理会话；拿不到立即拒绝，操作超上限、释放失败或断线
 * 一律弃用该会话，新会话从重新获取开始。禁止外部副作用。
 */
final class AdvisoryLock
{
    public const DEFAULT_OPERATION_LIMIT_MS = 2000;

    private readonly LockDialect $dialect;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param callable(): float|null $monotonicClock 测试注入单调时钟（秒）
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly LockRegistry $registry,
        private readonly string $target = '',
        ?callable $monotonicClock = null,
    ) {
        $this->dialect = LockDialect::fromConnection($conn);
        $this->clock = $monotonicClock === null
            ? static fn (): float => hrtime(true) / 1e9
            : \Closure::fromCallable($monotonicClock);
    }

    /**
     * 拿锁、执行、释放三段同会话；任一段失败即抛 LockUnavailable。
     *
     * @param callable(): mixed $operation 仅限同会话短操作，禁止外部副作用
     * @return mixed 操作返回值
     */
    public function run(LockResource $resource, callable $operation, int $operationLimitMs = self::DEFAULT_OPERATION_LIMIT_MS): mixed
    {
        $registered = $this->registry->resource($resource->key());
        if ($registered->backend() !== LockResource::BACKEND_ADVISORY || $resource->backend() !== LockResource::BACKEND_ADVISORY) {
            throw new LockUnavailable('cross_backend', '资源权威后端不是咨询锁：' . $resource->key());
        }
        if ($operationLimitMs <= 0) {
            throw new \InvalidArgumentException('咨询锁操作上限必须为正整数毫秒');
        }
        $key = $this->dialect->advisoryKey($resource, $this->target);
        $params = $this->dialect === LockDialect::Mysql ? ['name' => $key] : ['key' => $key];
        $got = $this->conn->executeQuery($this->dialect->advisoryAcquireSql(), $params)->fetchOne();
        if (!in_array($got, [true, 1, '1', 't'], true)) {
            throw new LockUnavailable('busy', '咨询锁被其他会话持有：' . $resource->key());
        }
        $started = ($this->clock)();
        $operationClosure = \Closure::fromCallable($operation);
        try {
            $result = $operationClosure->__invoke();
        } catch (\Throwable $error) {
            $this->releaseOrDiscard($key, $params, $resource);
            throw $error;
        }
        $elapsedMs = ((($this->clock)()) - $started) * 1000;
        $this->releaseOrDiscard($key, $params, $resource);
        if ($elapsedMs > $operationLimitMs) {
            throw new LockUnavailable('operation_timeout', '咨询锁操作超过 ' . $operationLimitMs . 'ms 上限');
        }

        return $result;
    }

    /**
     * 释放失败或返回值不明即销毁该物理会话：残留会话锁会挡住后续诊断。
     *
     * @param array<string, int|string> $params
     */
    private function releaseOrDiscard(int|string $key, array $params, LockResource $resource): void
    {
        try {
            $released = $this->conn->executeQuery($this->dialect->advisoryReleaseSql(), $params)->fetchOne();
        } catch (\Throwable $error) {
            $this->discardSession();
            throw new LockUnavailable('release_unknown', '咨询锁释放异常，会话已弃用：' . $error->getMessage(), $error);
        }
        // MySQL RELEASE_LOCK：1 已释放 / 0 非本会话持有 / NULL 锁不存在；PG 返回 bool
        if (!in_array($released, [true, 1, '1', 't'], true)) {
            $this->discardSession();
            throw new LockUnavailable('release_unknown', '咨询锁释放结果不明，会话已弃用：' . $resource->key());
        }
    }

    private function discardSession(): void
    {
        try {
            $this->conn->close();
        } catch (\Throwable) {
            // 已断开即达到弃用目的
        }
    }
}
