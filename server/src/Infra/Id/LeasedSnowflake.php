<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 受窗口许可约束的发号器。热路径只读本进程许可、墙钟和单调钟；
 * 数据库与见证端调用只发生在启动领取及续租定时器里。
 */
final class LeasedSnowflake
{
    /** @var \Closure(): int */
    private readonly \Closure $wallMs;

    /** @var \Closure(): int */
    private readonly \Closure $monoMs;

    /** @var \Closure(int): void */
    private readonly \Closure $sleepMs;

    private LeaseWindow $window;

    private bool $stopped = false;

    private bool $renewing = false;

    private ?LegacyIdPolicy $legacyIdPolicy = null;

    /**
     * @param callable(): int|null $wallMs UTC 墙钟毫秒
     * @param callable(): int|null $monoMs 单调钟毫秒
     * @param callable(int): void|null $sleepMs 毫秒睡眠，测试注入
     */
    public function __construct(
        private readonly SnowflakeGenerator $generator,
        LeaseWindow $window,
        private readonly IdNodeCommand $command,
        public readonly int $maxBackwardsMs,
        public readonly int $ownerPid,
        ?callable $wallMs = null,
        ?callable $monoMs = null,
        ?callable $sleepMs = null,
    ) {
        $this->window = $window;
        $this->wallMs = $wallMs === null ? self::systemWallMs(...) : \Closure::fromCallable($wallMs);
        $this->monoMs = $monoMs === null ? self::systemMonoMs(...) : \Closure::fromCallable($monoMs);
        $this->sleepMs = $sleepMs === null ? self::systemSleepMs(...) : \Closure::fromCallable($sleepMs);
    }

    /**
     * 取下一个号。每次读时钟、每次等待后、编码返回前都重新检查许可；
     * 单次调用总等待不超过 100ms，不做网络或数据库 I/O。
     *
     * @throws SnowflakeUnavailableException
     */
    public function next(): int
    {
        $waitStart = ($this->monoMs)();
        while (true) {
            $monoNow = ($this->monoMs)();
            if ($monoNow - $waitStart > SnowflakeConfig::NEXT_WAIT_MS) {
                $timeoutWallMs = ($this->wallMs)();
                if (!$this->stopped && $this->alive($timeoutWallMs, $monoNow) && $timeoutWallMs < $this->window->startMs) {
                    // 健康许可尚未开窗：本次可重试拒发，不能把未来窗口误判成时钟故障。
                    throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WaitingClock, '窗口尚未开放，本次发号可稍后重试');
                }
                $this->fault(SnowflakeUnavailableReason::ClockFault, '单次发号等待超过 100ms 预算');
            }
            $nowMs = ($this->wallMs)();
            $lastMs = $this->generator->lastMs();
            if ($lastMs >= 0 && $nowMs < $lastMs) {
                $backwardsMs = $lastMs - $nowMs;
                if ($backwardsMs >= $this->maxBackwardsMs) {
                    $this->fault(SnowflakeUnavailableReason::ClockFault, '时钟回拨达到配置阈值');
                }
                ($this->sleepMs)(1);
                continue;
            }
            $this->assertNotFused($nowMs, $monoNow);
            if ($nowMs < $this->window->startMs) {
                ($this->sleepMs)(1);
                continue;
            }
            if ($nowMs >= $this->window->endMs) {
                // 窗口尽头不是令牌犯罪现场：本次固定拒发，续租确认后调用方可重试。
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WindowExhausted, '当前已确认窗口没有剩余编码毫秒');
            }

            try {
                $id = $this->generator->tryIssue($nowMs);
            } catch (ClockBackwardsException $error) {
                $this->fault(SnowflakeUnavailableReason::ClockFault, '发号时钟或编码边界异常', $error);
            }
            if ($id !== null) {
                // 返回前最后一次检查是本 ID 的线性化点；检查失败则不交给调用方。
                $returnWallMs = ($this->wallMs)();
                $returnMonoMs = ($this->monoMs)();
                $this->assertNotFused($returnWallMs, $returnMonoMs);
                if (!$this->window->contains($returnWallMs)) {
                    throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WindowExhausted, '返回前窗口已耗尽，本号未交给调用方');
                }

                return $id;
            }
            ($this->sleepMs)(1);
        }
    }

    /** 续租只能串行；任何失败、超时或晚到确认都熔断本 token。 */
    public function renew(): void
    {
        if ($this->renewing) {
            $this->fault(SnowflakeUnavailableReason::RenewFailed, '同一进程禁止重叠续租');
        }
        $this->renewing = true;
        $old = $this->window;
        try {
            $this->assertNotFused(($this->wallMs)(), ($this->monoMs)());
            $next = $this->command->renew($old);
            if (!$this->alive(($this->wallMs)(), ($this->monoMs)())) {
                throw new SnowflakeUnavailableException(
                    SnowflakeUnavailableReason::LeaseExpired,
                    '续租确认晚于本地许可截止，本次 token 已熔断',
                );
            }
            if ($next->nodeId !== $old->nodeId || $next->ownerId !== $old->ownerId || $next->token() !== $old->token()) {
                throw new SnowflakeUnavailableException(
                    SnowflakeUnavailableReason::RenewFailed,
                    '续租确认绑定关系不一致，本次 token 已熔断',
                );
            }
            $this->window = $next;
        } catch (SnowflakeUnavailableException $error) {
            $this->stopped = true;
            throw $error;
        } catch (\Throwable $error) {
            $this->stopped = true;
            throw new SnowflakeUnavailableException(
                SnowflakeUnavailableReason::RenewFailed,
                '续租结果不明，本次 token 已熔断',
                $error,
            );
        } finally {
            $this->renewing = false;
        }
    }

    public function stop(): void
    {
        $this->stopped = true;
    }

    /** 只检查本地许可、时钟漂移和本地截止，不做任何 I/O。 */
    public function isReady(): bool
    {
        return !$this->stopped && $this->usable(($this->wallMs)(), ($this->monoMs)());
    }

    public function window(): LeaseWindow
    {
        return $this->window;
    }

    /** 存量编号策略跟随发号许可生命周期；同实例可重复登记，不同实例禁止热替换。 */
    public function mountLegacyIdPolicy(LegacyIdPolicy $policy): void
    {
        if ($this->legacyIdPolicy !== null && $this->legacyIdPolicy !== $policy) {
            throw new SnowflakeConfigException('存量编号策略已装配，运行期禁止热替换');
        }
        $this->legacyIdPolicy = $policy;
    }

    public function legacyIdPolicy(): ?LegacyIdPolicy
    {
        return $this->legacyIdPolicy;
    }

    /** 测试隔离专用；生产运行期不得调用。 */
    public function clearLegacyPolicy(): void
    {
        $env = getenv('APP_ENV');
        $value = $env === false ? ($_ENV['APP_ENV'] ?? '') : $env;
        if (is_string($value) && in_array(strtolower($value), ['production', 'prod'], true)) {
            throw new SnowflakeConfigException('生产环境禁止重置已装配的存量编号策略');
        }
        $this->legacyIdPolicy = null;
    }

    public function stopped(): bool
    {
        return $this->stopped;
    }

    /** 熔断类检查：停止、截止到达、样本漂移。等待窗口起点或尽头不属于熔断。 */
    private function assertNotFused(int $wallNowMs, int $monoNowMs): void
    {
        if ($this->stopped) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Stopped, '发号许可已停止');
        }
        if ($monoNowMs >= $this->window->deadlineMonoMs) {
            $this->fault(SnowflakeUnavailableReason::LeaseExpired, '本地发号许可截止到达');
        }
        $wallDelta = $wallNowMs - $this->window->wallAnchorMs;
        $monoDelta = $monoNowMs - $this->window->monoAnchorMs;
        if (abs($wallDelta - $monoDelta) > SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS) {
            $this->fault(SnowflakeUnavailableReason::ClockFault, '应用墙钟与单调钟外推偏差超过预算');
        }
    }

    private function fault(SnowflakeUnavailableReason $reason, string $message, ?\Throwable $previous = null): never
    {
        $this->stopped = true;
        throw new SnowflakeUnavailableException($reason, $message, $previous);
    }

    private function usable(int $wallNowMs, int $monoNowMs): bool
    {
        return $this->window->contains($wallNowMs) && $this->alive($wallNowMs, $monoNowMs);
    }

    /** 许可存活不含窗口包含：waiting_clock 期间也必须能续租到 active。 */
    private function alive(int $wallNowMs, int $monoNowMs): bool
    {
        if ($monoNowMs >= $this->window->deadlineMonoMs) {
            return false;
        }
        $wallDelta = $wallNowMs - $this->window->wallAnchorMs;
        $monoDelta = $monoNowMs - $this->window->monoAnchorMs;

        return abs($wallDelta - $monoDelta) <= SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS;
    }

    private static function systemWallMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }

    private static function systemMonoMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }

    private static function systemSleepMs(int $ms): void
    {
        usleep(max(1, $ms) * 1000);
    }
}
