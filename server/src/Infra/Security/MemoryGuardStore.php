<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Security;

use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Domain\Security\GuardStateMachine;
use Sandadmin\Domain\Security\GuardStore;
use Sandadmin\Domain\Security\GuardSubject;

/**
 * 单进程防爆破存储，供测试、单机开发或单 worker 部署使用。
 * 递增在同一段无等待 PHP 执行内完成，worker 内不会交错；跨 worker 必须改用
 * db/redis 共享驱动。每条状态都有到期时间，超出最大条数淘汰最久未触碰项。
 */
final class MemoryGuardStore implements GuardStore
{
    /** @var array<string, array{state: GuardSubject, expires: int, touched: int}> */
    private array $entries = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private readonly int $maxEntries;

    /** @param null|\Closure(): int $clock Unix 秒时钟 */
    public function __construct(?\Closure $clock = null, int $maxEntries = 10000)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->maxEntries = max(1, $maxEntries);
    }

    public function load(string $kind, string $subject): GuardSubject
    {
        $key = $this->key($kind, $subject);
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return GuardSubject::empty();
        }
        if ($entry['expires'] <= $this->now()) {
            unset($this->entries[$key]);

            return GuardSubject::empty();
        }
        $entry['touched'] = $this->now();
        $this->entries[$key] = $entry;

        return $entry['state'];
    }

    public function recordFailure(
        string $kind,
        string $subject,
        GuardPolicy $policy,
        bool $canLock,
        int $now,
        int $expiresAt,
    ): GuardSubject {
        $this->pruneAt($now);
        $key = $this->key($kind, $subject);
        $entry = $this->entries[$key] ?? null;
        $current = $entry === null || $entry['expires'] <= $now ? GuardSubject::empty() : $entry['state'];
        $state = GuardStateMachine::failure($current, $policy, $canLock, $now);
        $this->entries[$key] = [
            'state' => $state,
            'expires' => max($expiresAt, $now + 1),
            'touched' => $now,
        ];
        $this->evictOverflow();

        return $state;
    }

    public function clear(string $kind, string $subject): void
    {
        unset($this->entries[$this->key($kind, $subject)]);
    }

    public function prune(): int
    {
        return $this->pruneAt($this->now());
    }

    /** 测试与运行探针用：当前未过期条数。 */
    public function entries(): int
    {
        $this->prune();

        return count($this->entries);
    }

    private function pruneAt(int $now): int
    {
        $removed = 0;
        foreach ($this->entries as $key => $entry) {
            if ($entry['expires'] <= $now) {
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

    private function key(string $kind, string $subject): string
    {
        return $kind . ':' . $subject;
    }

    private function now(): int
    {
        return ($this->clock)();
    }
}
