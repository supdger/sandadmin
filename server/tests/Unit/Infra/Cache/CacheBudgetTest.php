<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Cache;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Cache\CacheBudget;
use Sandadmin\Infra\Cache\CacheCircuit;

/**
 * 兜底预算与熔断恢复：令牌桶 + 并发槽有界，超配拒绝；
 * Redis 晃动时熔断开、半开探针、三次成功关闭，恢复窗口限速重建。
 */
final class CacheBudgetTest extends TestCase
{
    public function testBudgetAndRollingOverlapAreBounded(): void
    {
        $now = 1000.0;
        $clock = function () use (&$now): float {
            return $now;
        };
        // 默认形状：每秒 2 次、突发 2、同时一句查询
        $budget = new CacheBudget($clock, 2, 2, 1);
        self::assertNotNull($budget->tryAcquire());
        // 并发槽占满：第二次立即拒绝（429 语义）
        self::assertNull($budget->tryAcquire());
        $budget->release();
        // 槽位空了但令牌耗尽：仍拒绝
        self::assertNotNull($budget->tryAcquire());
        self::assertNull($budget->tryAcquire());
        $budget->release();
        // 半秒回补一枚令牌（速率 2/s），滚动重叠不放大包络
        $now += 0.5;
        self::assertNotNull($budget->tryAcquire());
        self::assertNull($budget->tryAcquire());
        $budget->release();
        // 令牌桶有突发上限：静置再久也只有 burst=2 枚
        $now += 30.0;
        self::assertNotNull($budget->tryAcquire());
        $budget->release();
        self::assertNotNull($budget->tryAcquire());
        $budget->release();
        self::assertNull($budget->tryAcquire());

        // 16 槽上限形状：滚动态恰好 16 并发，第 17 个拒绝
        $wide = new CacheBudget($clock, 32, 32, 16);
        for ($i = 0; $i < 16; $i++) {
            self::assertNotNull($wide->tryAcquire(), '第 ' . ($i + 1) . ' 槽应可用');
        }
        self::assertSame(16, $wide->activeCount());
        self::assertNull($wide->tryAcquire());
        for ($i = 0; $i < 16; $i++) {
            $wide->release();
        }
        self::assertSame(0, $wide->activeCount());

        // 超配拒绝：包络上限之外的配置不得构造
        $this->expectException(\InvalidArgumentException::class);
        new CacheBudget($clock, 33, 2, 1);
    }

    public function testBudgetRejectsExcessBurstAndConcurrency(): void
    {
        $clock = static fn (): float => 0.0;
        $this->expectException(\InvalidArgumentException::class);
        new CacheBudget($clock, 2, 33, 1);
    }

    public function testBudgetRejectsExcessConcurrency(): void
    {
        $clock = static fn (): float => 0.0;
        $this->expectException(\InvalidArgumentException::class);
        new CacheBudget($clock, 2, 2, 17);
    }

    public function testCircuitRecoversGradually(): void
    {
        $now = 1000.0;
        $clock = function () use (&$now): float {
            return $now;
        };
        $circuit = new CacheCircuit($clock);

        // 任一次连接错误即 open
        self::assertSame(CacheCircuit::CLOSED, $circuit->state());
        $circuit->reportFailure();
        self::assertSame(CacheCircuit::OPEN, $circuit->state());
        self::assertFalse($circuit->isAvailable());

        // open 持续 5s：4.9s 仍 open，5s 后 half-open
        $now += 4.9;
        self::assertSame(CacheCircuit::OPEN, $circuit->state());
        $now += 0.2;
        self::assertSame(CacheCircuit::HALF_OPEN, $circuit->state());

        // 半开探针每 2s 一次：连着三次成功才关闭
        self::assertTrue($circuit->canProbe());
        $circuit->reportProbeStarted();
        self::assertFalse($circuit->canProbe());
        $circuit->reportSuccess();
        $now += 2.0;
        self::assertTrue($circuit->canProbe());
        $circuit->reportProbeStarted();
        $circuit->reportSuccess();
        // 两次还不够
        self::assertSame(CacheCircuit::HALF_OPEN, $circuit->state());
        $now += 2.0;
        $circuit->reportProbeStarted();
        $circuit->reportSuccess();
        self::assertSame(CacheCircuit::CLOSED, $circuit->state());

        // 恢复窗口 10s：每 worker 每秒至多一次正常重建
        self::assertTrue($circuit->inRecovery());
        self::assertTrue($circuit->allowRebuild());
        self::assertFalse($circuit->allowRebuild());
        $now += 1.0;
        self::assertTrue($circuit->allowRebuild());
        $now += 9.5;
        self::assertFalse($circuit->inRecovery());
        self::assertTrue($circuit->allowRebuild());
        self::assertTrue($circuit->allowRebuild());

        // Redis 晃动：恢复期中再次故障立即重新 open
        $circuit->reportFailure();
        self::assertSame(CacheCircuit::OPEN, $circuit->state());
    }

    public function testDbFallbackCircuitNeedsThreeFailures(): void
    {
        $now = 0.0;
        $clock = function () use (&$now): float {
            return $now;
        };
        // DB 兜底独立熔断：三次连续故障开 10s，半开一次探针成功即恢复
        $circuit = new CacheCircuit($clock, 10, 2000, 1, 0, 3);
        $circuit->reportFailure();
        $circuit->reportFailure();
        self::assertSame(CacheCircuit::CLOSED, $circuit->state());
        $circuit->reportFailure();
        self::assertSame(CacheCircuit::OPEN, $circuit->state());
        // 连续故障计数被成功打断：两次失败 + 成功 + 两次失败仍不开
        $openCircuit = new CacheCircuit($clock, 10, 2000, 1, 0, 3);
        $openCircuit->reportFailure();
        $openCircuit->reportFailure();
        $openCircuit->reportSuccess();
        $openCircuit->reportFailure();
        $openCircuit->reportFailure();
        self::assertSame(CacheCircuit::CLOSED, $openCircuit->state());
    }
}
