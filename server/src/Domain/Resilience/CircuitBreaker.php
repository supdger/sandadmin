<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/**
 * 下游依赖熔断器。打开态与半开名额满时不触碰下游、直接快速失败；
 * 半开探测成功达到配置数量后关闭，任一探测失败或变慢立即重新打开。
 */
final class CircuitBreaker
{
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param null|\Closure(): int $clock 毫秒时钟 */
    public function __construct(
        private readonly CircuitBackend $backend,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     * @throws CircuitOpenException 熔断打开或半开探测名额已满
     */
    public function call(string $name, CircuitPolicy $policy, \Closure $operation): mixed
    {
        if ($name === '') {
            throw new \InvalidArgumentException('熔断器名称不能为空');
        }
        $gate = $this->backend->acquire($name, $policy);
        if (!$gate->allowed) {
            throw new CircuitOpenException($name, $gate->retryAfterMs);
        }
        $permit = $gate->permit;
        if (!$permit instanceof CircuitPermit) {
            throw new \RuntimeException('熔断后端放行时未返回许可');
        }

        $started = ($this->clock)();
        try {
            $result = ($operation)();
        } catch (\Throwable $error) {
            $duration = max(0, ($this->clock)() - $started);
            try {
                $this->backend->complete($name, $policy, false, $duration, $permit);
            } catch (\Throwable) {
                // 业务异常优先；后端故障由下一次 acquire 显式暴露。
            }
            throw $error;
        }

        $duration = max(0, ($this->clock)() - $started);
        try {
            $this->backend->complete($name, $policy, true, $duration, $permit);
        } catch (\Throwable $error) {
            // 下游已经返回成功，记账故障不能把该结果改报失败并诱发重试放大。
            error_log('熔断成功记账失败 ' . $error::class);
        }

        return $result;
    }

    public function snapshot(string $name, CircuitPolicy $policy): CircuitSnapshot
    {
        return $this->backend->snapshot($name, $policy);
    }
}
