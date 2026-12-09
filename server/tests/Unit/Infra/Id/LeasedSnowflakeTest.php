<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\LeaseWindow;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Tests\Support\FakeNodeCommand;
use Sandadmin\Tests\Support\IdTestFactory;

/** 许可发号器：每次等待后重查窗口；小回拨有限等待，大回拨、越界与截止永久熔断。 */
final class LeasedSnowflakeTest extends TestCase
{
    /** @return array{0:LeasedSnowflake,1:int,2:int,3:callable(int,int):void} */
    private function leased(int $start, int $end, int $wall, int $mono, int $backwards = 10, int $sleepWallCorrection = 0): array
    {
        $wallNow = $wall;
        $monoNow = $mono;
        $window = new LeaseWindow(
            3,
            str_repeat('a', 32),
            random_bytes(32),
            1,
            $start,
            $end,
            $start + 15000,
            $mono + 15000,
            'test-session',
            IdTestFactory::target(),
            $wall,
            $mono,
        );
        $move = static function (int $wallDelta, int $monoDelta) use (&$wallNow, &$monoNow): void {
            $wallNow += $wallDelta;
            $monoNow += $monoDelta;
        };
        $leased = new LeasedSnowflake(
            new SnowflakeGenerator(3),
            $window,
            new FakeNodeCommand(),
            $backwards,
            getmypid() ?: 1,
            static function () use (&$wallNow): int {
                return $wallNow;
            },
            static function () use (&$monoNow): int {
                return $monoNow;
            },
            static function (int $ms) use (&$wallNow, &$monoNow, &$sleepWallCorrection): void {
                $wallNow += $ms + $sleepWallCorrection;
                $monoNow += $ms;
                $sleepWallCorrection = 0;
            },
        );

        return [$leased, $wallNow, $monoNow, $move];
    }

    public function testIssuesOnlyInsideHalfOpenWindow(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased] = $this->leased($base, $base + 10, $base, 1000);
        $id = $leased->next();
        self::assertSame($base, SnowflakeGenerator::decode($id)['ms']);

        [$atEnd] = $this->leased($base, $base + 10, $base + 10, 1000);
        try {
            $atEnd->next();
            self::fail('窗口排他上界不得发号');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WindowExhausted, $error->reason);
        }
        self::assertFalse($atEnd->isReady());
    }

    public function testSmallBackwardsWaitsAndDoesNotReissue(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased, , , $move] = $this->leased($base, $base + 100, $base, 1000, 10, 8);
        $first = $leased->next();
        //  sleep 回调每次让两钟同步前进 1ms；墙钟先小幅回拨 9ms，低于阈值 10ms。
        $move(-9, 0);
        $second = $leased->next();
        self::assertSame($base, SnowflakeGenerator::decode($second)['ms']);
        self::assertSame(1, SnowflakeGenerator::decode($second)['sequence']);
        self::assertNotSame($first, $second);
    }

    public function testBackwardsAtThresholdFusesToken(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased, , , $move] = $this->leased($base, $base + 100, $base, 1000);
        $leased->next();
        $move(-10, 0);
        try {
            $leased->next();
            self::fail('达到回拨阈值必须拒发');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::ClockFault, $error->reason);
        }
        self::assertFalse($leased->isReady());
        $move(20, 20);
        try {
            $leased->next();
            self::fail('旧 token 修正时钟后也不得复活');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::Stopped, $error->reason);
        }
    }

    public function testLocalDeadlineFusesWithoutDatabaseCall(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        $wall = $base;
        $mono = 1000;
        $window = new LeaseWindow(3, str_repeat('a', 32), random_bytes(32), 1, $base, $base + 1000, $base + 15000, $mono + 10, 's', IdTestFactory::target(), $wall, $mono);
        $command = new FakeNodeCommand();
        $leased = new LeasedSnowflake(new SnowflakeGenerator(3), $window, $command, 10, getmypid() ?: 1, static fn (): int => $wall, static fn (): int => $mono + 11, static function (): void {
        });
        try {
            $leased->next();
            self::fail('越过本地截止不得发号');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::LeaseExpired, $error->reason);
        }
    }

    public function testSequenceExhaustionWaitsInsideSingleNextBudget(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased] = $this->leased($base, $base + 100, $base, 1000);
        $ids = [];
        for ($i = 0; $i <= SnowflakeGenerator::SEQUENCE_MAX + 1; $i++) {
            $ids[] = $leased->next();
        }
        self::assertSame(SnowflakeGenerator::SEQUENCE_MAX + 2, count(array_unique($ids)));
        self::assertSame($base + 1, SnowflakeGenerator::decode((int) end($ids))['ms']);
    }
    public function testWaitingClockDoesNotFuseBeforeBudget(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased] = $this->leased($base + 3, $base + 100, $base, 1000);
        $id = $leased->next();
        self::assertSame($base + 3, SnowflakeGenerator::decode($id)['ms']);
        self::assertFalse($leased->stopped());
    }

    public function testWindowExhaustionRefusesWithoutFusingToken(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased] = $this->leased($base, $base + 10, $base + 10, 1000);
        try {
            $leased->next();
            self::fail('窗口排他上界不得发号');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WindowExhausted, $error->reason);
        }
        self::assertFalse($leased->stopped());
    }

    public function testTokenCannotSerializeOrAppearInDebugOutput(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        $token = str_repeat('x', 32);
        $window = new LeaseWindow(3, str_repeat('a', 32), $token, 1, $base, $base + 100, $base + 15000, 16000, 'session-secret', IdTestFactory::target(), $base, 1000);
        try {
            serialize($window);
            self::fail('许可令牌禁止序列化');
        } catch (\Exception $error) {
            self::assertStringContainsString("Serialization of 'SplFileObject' is not allowed", $error->getMessage());
        }
        ob_start();
        var_dump($window);
        $debug = (string) ob_get_clean();
        self::assertStringNotContainsString($token, $debug);
        self::assertStringNotContainsString('session-secret', $debug);
        self::assertStringNotContainsString('127.0.0.1', $debug);
        $exported = var_export($window, true);
        self::assertStringNotContainsString($token, $exported);
        self::assertStringNotContainsString('session-secret', print_r($window, true));
    }

    public function testRenewKeepsWaitingClockPermitAliveUntilWindowStart(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        $wall = $base - 100;
        $mono = 1000;
        $window = new LeaseWindow(3, str_repeat('a', 32), random_bytes(32), 1, $base, $base + 10000, $base + 15000, $mono + 12000, 's', IdTestFactory::target(), $wall, $mono);
        $command = new FakeNodeCommand();
        $leased = new LeasedSnowflake(new SnowflakeGenerator(3), $window, $command, 10, getmypid() ?: 1, static fn (): int => $wall, static fn (): int => $mono, static function (): void {
        });
        $leased->renew();
        self::assertFalse($leased->stopped());
    }


    public function testFarFutureWindowBudgetReturnsRetryableWithoutFusingLease(): void
    {
        $base = SnowflakeGenerator::EPOCH_MS + 5000;
        [$leased] = $this->leased($base + 7000, $base + 8000, $base, 1000, 10, -1);
        try {
            $leased->next();
            self::fail('尚未开窗且超过单次预算必须本次拒发');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WaitingClock, $error->reason);
        }
        self::assertFalse($leased->stopped());
    }
}
