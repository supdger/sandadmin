<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\RateAlgorithm;
use Sandadmin\Domain\Security\RateBackend;
use Sandadmin\Domain\Security\RateOutcome;
use Sandadmin\Domain\Security\RateRule;

/**
 * 单进程内存后端，供测试、单机开发或单 worker 部署使用。
 * 多 worker 生产环境必须使用分布式后端；本实现带 TTL 清理与最大条数淘汰，
 * 常驻进程不会因唯一键增长而无限占用内存。
 */
final class MemoryRateBackend implements RateBackend
{
    /** @var array<string, array{events: list<int>, tokens: float, updated: int, touched: int}> */
    private array $buckets = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private readonly int $maxEntries;

    private readonly int $idleMs;

    /** @param null|\Closure(): int $clock 毫秒时钟 */
    public function __construct(?\Closure $clock = null, int $maxEntries = 10000, int $idleSeconds = 3600)
    {
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->maxEntries = max(1, $maxEntries);
        $this->idleMs = max(1, $idleSeconds) * 1000;
    }

    public function consume(string $key, RateRule $rule, int $cost = 1): RateOutcome
    {
        if ($cost < 1) {
            throw new \InvalidArgumentException('限流成本必须为正数');
        }
        $now = $this->now();
        $this->pruneAt($now);
        $entry = $this->buckets[$key] ?? ['events' => [], 'tokens' => (float) $rule->limit, 'updated' => $now, 'touched' => $now];
        $outcome = match ($rule->algorithm) {
            RateAlgorithm::SlidingWindow => $this->sliding($entry, $rule, $cost, $now),
            RateAlgorithm::TokenBucket => $this->token($entry, $rule, $cost, $now),
        };
        $entry['touched'] = $now;
        $this->buckets[$key] = $entry;
        $this->evictOverflow();

        return $outcome;
    }

    public function prune(): int
    {
        return $this->pruneAt($this->now());
    }

    /**
     * @param array{events: list<int>, tokens: float, updated: int, touched: int} $entry
     */
    private function sliding(array &$entry, RateRule $rule, int $cost, int $now): RateOutcome
    {
        $windowMs = $rule->windowSeconds * 1000;
        $cutoff = $now - $windowMs;
        $events = [];
        foreach ($entry['events'] as $event) {
            if ($event > $cutoff) {
                $events[] = $event;
            }
        }
        $count = count($events);
        $allowed = $count + $cost <= $rule->limit;
        $retryAfter = 0;
        if ($allowed) {
            for ($index = 0; $index < $cost; $index++) {
                $events[] = $now;
            }
            $count += $cost;
        } elseif ($events !== []) {
            $expireCount = max(1, $count + $cost - $rule->limit);
            $waitAt = $events[min($expireCount, count($events)) - 1] + $windowMs;
            $retryAfter = max(1, (int) ceil(($waitAt - $now) / 1000));
        } else {
            $retryAfter = 1;
        }
        $entry['events'] = $events;
        $entry['tokens'] = 0.0;
        $entry['updated'] = $now;
        $remaining = max(0, $rule->limit - $count);
        $reset = $events === [] ? (int) ceil($now / 1000) : (int) ceil(($events[0] + $windowMs) / 1000);

        return new RateOutcome($allowed, $rule, $remaining, $retryAfter, $reset);
    }

    /**
     * @param array{events: list<int>, tokens: float, updated: int, touched: int} $entry
     */
    private function token(array &$entry, RateRule $rule, int $cost, int $now): RateOutcome
    {
        $windowMs = $rule->windowSeconds * 1000;
        $rate = $rule->limit / $windowMs;
        $tokens = min((float) $rule->limit, $entry['tokens'] + max(0, $now - $entry['updated']) * $rate);
        $allowed = $tokens >= $cost;
        if ($allowed) {
            $tokens -= $cost;
        }
        $retryAfter = $allowed ? 0 : max(1, (int) ceil(($cost - $tokens) / $rate / 1000));
        $fullMs = $tokens >= $rule->limit ? 0 : (int) ceil(($rule->limit - $tokens) / $rate);
        $entry['events'] = [];
        $entry['tokens'] = $tokens;
        $entry['updated'] = $now;

        return new RateOutcome(
            $allowed,
            $rule,
            (int) floor($tokens),
            $retryAfter,
            (int) ceil(($now + $fullMs) / 1000),
        );
    }

    private function pruneAt(int $now): int
    {
        $removed = 0;
        foreach ($this->buckets as $key => $entry) {
            if ($now - $entry['touched'] > $this->idleMs) {
                unset($this->buckets[$key]);
                $removed++;
            }
        }

        return $removed;
    }

    private function evictOverflow(): void
    {
        $overflow = count($this->buckets) - $this->maxEntries;
        if ($overflow <= 0) {
            return;
        }
        $keys = array_keys($this->buckets);
        usort($keys, function (string $left, string $right): int {
            return $this->buckets[$left]['touched'] <=> $this->buckets[$right]['touched'];
        });
        foreach (array_slice($keys, 0, $overflow) as $key) {
            unset($this->buckets[$key]);
        }
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
