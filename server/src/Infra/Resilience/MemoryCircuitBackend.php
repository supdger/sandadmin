<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Resilience;

use Sandadmin\Domain\Resilience\CircuitBackend;
use Sandadmin\Domain\Resilience\CircuitGate;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitSnapshot;
use Sandadmin\Domain\Resilience\CircuitState;

/**
 * 单进程熔断后端，供测试、单机开发或单 worker 部署使用；生产装配经容器单例注入。
 * 半开探测许可带唯一编号、代次与到期毫秒，核销在同一段无等待 PHP 执行内完成；
 * 跨 worker 必须使用 Redis 后端。状态带空闲 TTL 与最大条数淘汰。
 */
final class MemoryCircuitBackend implements CircuitBackend
{
    /** @var array<string, array{state: CircuitState, events: list<int>, opened: int, generation: int, permits: array<string, int>, forfeited: array<string, int>, probes: int, issued: int, forfeits: int, touched: int}> */
    private array $entries = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private readonly int $maxEntries;

    private readonly int $idleMs;

    /** @param null|\Closure(): int $clock 毫秒时钟 */
    public function __construct(?\Closure $clock = null, int $maxEntries = 1000, int $idleSeconds = 3600)
    {
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->maxEntries = max(1, $maxEntries);
        $this->idleMs = max(1, $idleSeconds) * 1000;
    }

    public function acquire(string $name, CircuitPolicy $policy): CircuitGate
    {
        $now = $this->now();
        $this->pruneAt($now);
        $entry = $this->entry($name, $now);
        if ($entry['state'] === CircuitState::Open) {
            $wait = $entry['opened'] + $policy->openMs - $now;
            if ($wait > 0) {
                $this->entries[$name] = $entry;
                $this->evictOverflow();

                return new CircuitGate(false, CircuitState::Open, $wait, false, null);
            }
            $entry['state'] = CircuitState::HalfOpen;
            $entry['generation']++;
            $entry['permits'] = [];
            $entry['forfeited'] = [];
            $entry['probes'] = 0;
            $entry['issued'] = 0;
            $entry['forfeits'] = 0;
        }
        if ($entry['state'] === CircuitState::HalfOpen) {
            [$activePermits, $expiredPermits] = self::activePermits($entry['permits'], $now);
            $entry['permits'] = $activePermits;
            foreach ($expiredPermits as $expiredId => $expiredAt) {
                $entry['forfeited'][$expiredId] = $expiredAt;
            }
            $entry['forfeits'] += count($expiredPermits);
            if ($entry['issued'] - $entry['forfeits'] >= $policy->halfOpenPermits) {
                $entry['touched'] = $now;
                $this->entries[$name] = $entry;
                $this->evictOverflow();

                return new CircuitGate(false, CircuitState::HalfOpen, min(1000, $policy->openMs), false, null);
            }
            $id = self::permitId($entry['permits']);
            $expires = $now + $policy->permitMs;
            $entry['permits'][$id] = $expires;
            $entry['issued']++;
            $entry['touched'] = $now;
            $this->entries[$name] = $entry;
            $this->evictOverflow();
            $permit = new CircuitPermit($id, $entry['generation'], $expires, true);

            return new CircuitGate(true, CircuitState::HalfOpen, 0, true, $permit);
        }
        // 闭合态不限并发但许可同样落表：complete 必须按唯一编号原子核销，
        // 同一许可重放不能重复写入滚动窗口。
        $id = self::permitId($entry['permits']);
        $expires = $now + $policy->permitMs;
        $entry['permits'][$id] = $expires;
        $entry['touched'] = $now;
        $this->entries[$name] = $entry;
        $this->evictOverflow();
        $permit = new CircuitPermit($id, $entry['generation'], $expires, false);

        return new CircuitGate(true, CircuitState::Closed, 0, false, $permit);
    }

    public function complete(string $name, CircuitPolicy $policy, bool $success, int $durationMs, CircuitPermit $permit): CircuitSnapshot
    {
        $now = $this->now();
        $entry = $this->entry($name, $now);
        [$entry['permits'], $expiredPermits] = self::activePermits($entry['permits'], $now);
        foreach ($expiredPermits as $expiredId => $expiredAt) {
            $entry['forfeited'][$expiredId] = $expiredAt;
        }
        $entry['forfeits'] += count($expiredPermits);
        $valid = $permit->generation === $entry['generation']
            && ((array_key_exists($permit->id, $entry['permits']) && $entry['permits'][$permit->id] === $permit->expiresAtMs)
                || (array_key_exists($permit->id, $entry['forfeited']) && $entry['forfeited'][$permit->id] === $permit->expiresAtMs));
        $slow = $durationMs >= $policy->slowMs;
        if ($valid) {
            // 先核销再推进：过期只释放半开名额，不丢弃同代在途结果；
            // 同一许可即使跨到期点复用，也只能影响一次调用结果。
            unset($entry['permits'][$permit->id], $entry['forfeited'][$permit->id]);
        }
        if ($valid && $permit->probe && in_array($entry['state'], [CircuitState::HalfOpen, CircuitState::Closed], true)) {
            if (!$success || $slow) {
                // 半开关闭不代表早前同代探测凭空消失；许可仍有效时，
                // 迟到的失败必须能越过短暂关闭把熔断器重新打开。
                $entry = $this->opened($entry, $now);
            } elseif ($entry['state'] === CircuitState::HalfOpen) {
                $entry['probes']++;
                if ($entry['probes'] >= $policy->halfOpenPermits) {
                    // 关闭不清空未核销的同代许可，也不推进代次：否则到期释放名额后
                    // 仍在飞的探测失败会被跨代规则吞掉。迟到成功只核销，不改闭合窗口。
                    $entry['state'] = CircuitState::Closed;
                    $entry['events'] = [];
                    $entry['opened'] = 0;
                    $entry['probes'] = 0;
                    $entry['issued'] = 0;
                    $entry['forfeits'] = 0;
                }
            }
        } elseif ($valid && !$permit->probe && $entry['state'] === CircuitState::Closed) {
            $event = ($success ? 0 : 1) | ($slow ? 2 : 0);
            $entry['events'][] = $event;
            if (count($entry['events']) > $policy->windowSize) {
                array_shift($entry['events']);
            }
            $total = count($entry['events']);
            $failed = $this->countEvents($entry['events'], 1);
            $slowCount = $this->countEvents($entry['events'], 2);
            if ($total >= $policy->minimumCalls
                && ($failed * 100 >= $total * $policy->failurePercent
                    || $slowCount * 100 >= $total * $policy->slowPercent)) {
                $entry = $this->opened($entry, $now);
            }
        }
        $entry['touched'] = $now;
        $this->entries[$name] = $entry;
        $this->evictOverflow();

        return $this->snapshotAt($entry, $policy, $now);
    }

    public function snapshot(string $name, CircuitPolicy $policy): CircuitSnapshot
    {
        $now = $this->now();

        return $this->snapshotAt($this->entry($name, $now), $policy, $now);
    }

    public function prune(): int
    {
        return $this->pruneAt($this->now());
    }

    /** 测试与运行探针用：当前状态条数。 */
    public function entries(): int
    {
        return count($this->entries);
    }

    /** @return array{state: CircuitState, events: list<int>, opened: int, generation: int, permits: array<string, int>, forfeited: array<string, int>, probes: int, issued: int, forfeits: int, touched: int} */
    private function entry(string $name, int $now): array
    {
        return $this->entries[$name] ?? [
            'state' => CircuitState::Closed,
            'events' => [],
            'opened' => 0,
            'generation' => 0,
            'permits' => [],
            'forfeited' => [],
            'probes' => 0,
            'issued' => 0,
            'forfeits' => 0,
            'touched' => $now,
        ];
    }

    /**
     * @param array{state: CircuitState, events: list<int>, opened: int, generation: int, permits: array<string, int>, forfeited: array<string, int>, probes: int, issued: int, forfeits: int, touched: int} $entry
     * @return array{state: CircuitState, events: list<int>, opened: int, generation: int, permits: array<string, int>, forfeited: array<string, int>, probes: int, issued: int, forfeits: int, touched: int}
     */
    private function opened(array $entry, int $now): array
    {
        $entry['state'] = CircuitState::Open;
        $entry['opened'] = $now;
        $entry['generation']++;
        $entry['permits'] = [];
        $entry['forfeited'] = [];
        $entry['probes'] = 0;
        $entry['issued'] = 0;
        $entry['forfeits'] = 0;

        return $entry;
    }

    /**
     * @param array<string, int> $permits
     * @return array{array<string, int>, array<string, int>}
     */
    private static function activePermits(array $permits, int $now): array
    {
        $expired = [];
        foreach ($permits as $id => $expires) {
            if ($expires <= $now) {
                unset($permits[$id]);
                $expired[$id] = $expires;
            }
        }

        return [$permits, $expired];
    }

    /** @param array<string, int> $existing */
    private static function permitId(array $existing): string
    {
        do {
            $id = bin2hex(random_bytes(16));
        } while (array_key_exists($id, $existing));

        return $id;
    }

    /** @param list<int> $events */
    private function countEvents(array $events, int $bit): int
    {
        $count = 0;
        foreach ($events as $event) {
            if (($event & $bit) !== 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array{state: CircuitState, events: list<int>, opened: int, generation: int, permits: array<string, int>, forfeited: array<string, int>, probes: int, issued: int, forfeits: int, touched: int} $entry
     */
    private function snapshotAt(array $entry, CircuitPolicy $policy, int $now): CircuitSnapshot
    {
        $total = count($entry['events']);
        $failed = $this->countEvents($entry['events'], 1);
        $slow = $this->countEvents($entry['events'], 2);
        $retryAfter = $entry['state'] === CircuitState::Open ? max(0, $entry['opened'] + $policy->openMs - $now) : 0;

        return new CircuitSnapshot(
            $entry['state'],
            $total,
            $failed,
            $slow,
            $total === 0 ? 0.0 : $failed * 100 / $total,
            $total === 0 ? 0.0 : $slow * 100 / $total,
            $retryAfter,
        );
    }

    private function pruneAt(int $now): int
    {
        $removed = 0;
        foreach ($this->entries as $key => $entry) {
            [$entry['permits'], $expiredPermits] = self::activePermits($entry['permits'], $now);
            foreach ($expiredPermits as $expiredId => $expiredAt) {
                $entry['forfeited'][$expiredId] = $expiredAt;
            }
            $entry['forfeits'] += count($expiredPermits);
            $this->entries[$key] = $entry;
            if ($entry['permits'] === [] && $now - $entry['touched'] > $this->idleMs) {
                unset($this->entries[$key]);
                $removed++;
            }
        }

        return $removed;
    }

    private function evictOverflow(): void
    {
        $overflow = count($this->entries) - $this->maxEntries;
        if ($overflow <= 0) {
            return;
        }
        $keys = array_keys($this->entries);
        usort($keys, function (string $left, string $right): int {
            return $this->entries[$left]['touched'] <=> $this->entries[$right]['touched'];
        });
        foreach (array_slice($keys, 0, $overflow) as $key) {
            unset($this->entries[$key]);
        }
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
