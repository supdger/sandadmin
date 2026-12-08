<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Resilience;

use Sandadmin\Domain\Resilience\CircuitBackend;
use Sandadmin\Domain\Resilience\CircuitGate;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitSnapshot;
use Sandadmin\Domain\Resilience\CircuitState;

/**
 * 单进程熔断后端，供测试、单机开发或单 worker 部署使用。
 * 状态带空闲 TTL 与最大条数淘汰，常驻进程不会因下游名称增长而无限占用内存。
 */
final class MemoryCircuitBackend implements CircuitBackend
{
    /** @var array<string, array{state: CircuitState, events: list<int>, opened: int, inflight: int, probes: int, probe_since: int, touched: int}> */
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

                return new CircuitGate(false, CircuitState::Open, $wait, false);
            }
            $entry['state'] = CircuitState::HalfOpen;
            $entry['inflight'] = 0;
            $entry['probes'] = 0;
            $entry['probe_since'] = 0;
        }
        if ($entry['state'] === CircuitState::HalfOpen) {
            if ($entry['inflight'] > 0 && $entry['probe_since'] > 0 && $now - $entry['probe_since'] > $policy->openMs) {
                $entry['inflight'] = 0;
                $entry['probes'] = 0;
                $entry['probe_since'] = 0;
            }
            if ($entry['inflight'] >= $policy->halfOpenPermits) {
                $this->entries[$name] = $entry;
                $this->evictOverflow();

                return new CircuitGate(false, CircuitState::HalfOpen, min(1000, $policy->openMs), false);
            }
            $entry['inflight']++;
            $entry['probe_since'] = $now;
            $entry['touched'] = $now;
            $this->entries[$name] = $entry;
            $this->evictOverflow();

            return new CircuitGate(true, CircuitState::HalfOpen, 0, true);
        }
        $entry['touched'] = $now;
        $this->entries[$name] = $entry;
        $this->evictOverflow();

        return new CircuitGate(true, CircuitState::Closed, 0, false);
    }

    public function complete(string $name, CircuitPolicy $policy, bool $success, int $durationMs, bool $probe): CircuitSnapshot
    {
        $now = $this->now();
        $entry = $this->entry($name, $now);
        $slow = $durationMs >= $policy->slowMs;
        if ($probe && $entry['state'] === CircuitState::HalfOpen) {
            $entry['inflight'] = max(0, $entry['inflight'] - 1);
            if (!$success || $slow) {
                $entry = $this->opened($entry, $now);
            } else {
                $entry['probes']++;
                if ($entry['probes'] >= $policy->halfOpenPermits) {
                    $entry['state'] = CircuitState::Closed;
                    $entry['events'] = [];
                    $entry['opened'] = 0;
                    $entry['inflight'] = 0;
                    $entry['probes'] = 0;
                    $entry['probe_since'] = 0;
                }
            }
        } elseif (!$probe && $entry['state'] === CircuitState::Closed) {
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

    /** @return array{state: CircuitState, events: list<int>, opened: int, inflight: int, probes: int, probe_since: int, touched: int} */
    private function entry(string $name, int $now): array
    {
        return $this->entries[$name] ?? [
            'state' => CircuitState::Closed,
            'events' => [],
            'opened' => 0,
            'inflight' => 0,
            'probes' => 0,
            'probe_since' => 0,
            'touched' => $now,
        ];
    }

    /**
     * @param array{state: CircuitState, events: list<int>, opened: int, inflight: int, probes: int, probe_since: int, touched: int} $entry
     * @return array{state: CircuitState, events: list<int>, opened: int, inflight: int, probes: int, probe_since: int, touched: int}
     */
    private function opened(array $entry, int $now): array
    {
        $entry['state'] = CircuitState::Open;
        $entry['opened'] = $now;
        $entry['inflight'] = 0;
        $entry['probes'] = 0;
        $entry['probe_since'] = 0;

        return $entry;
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
     * @param array{state: CircuitState, events: list<int>, opened: int, inflight: int, probes: int, probe_since: int, touched: int} $entry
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
            if ($entry['inflight'] === 0 && $now - $entry['touched'] > $this->idleMs) {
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
