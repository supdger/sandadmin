<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 单个 HTTP 请求、任务 tick、心跳 tick 或 CLI 执行单元内的数据库使用状态。 */
final class DatabaseUse
{
    private ?VerifiedDatabaseSubject $subject = null;

    private bool $pinned = false;

    private bool $transactional = false;

    private bool $closed = false;

    /** @var array<string, true> */
    private array $usedConnections = [];

    /** @var list<\Closure(): void> */
    private array $cleanups = [];

    public function __construct(
        private readonly ?string $topologyEpoch,
        private readonly int $ownerPid,
    ) {
    }

    public static function begin(?string $topologyEpoch): self
    {
        return new self($topologyEpoch, getmypid() ?: 0);
    }

    public function bindSubject(VerifiedDatabaseSubject $subject): void
    {
        $this->assertOpen();
        if ($this->subject instanceof VerifiedDatabaseSubject && $this->subject->subjectKey !== $subject->subjectKey) {
            throw new \LogicException('数据库执行单元的主体一经绑定不可替换');
        }
        $this->subject = $subject;
    }

    public function subject(): ?VerifiedDatabaseSubject
    {
        return $this->subject;
    }

    public function pin(): void
    {
        $this->assertOpen();
        $this->pinned = true;
    }

    public function pinned(): bool
    {
        return $this->pinned;
    }

    public function enterTransaction(): void
    {
        $this->pin();
        $this->transactional = true;
    }

    public function leaveTransaction(): void
    {
        $this->transactional = false;
    }

    public function transactional(): bool
    {
        return $this->transactional;
    }

    /** 返回本次是否是该执行单元第一次使用此逻辑角色。 */
    public function noteConnection(string $logicalName): bool
    {
        $this->assertOpen();
        if (isset($this->usedConnections[$logicalName])) {
            return false;
        }
        $this->usedConnections[$logicalName] = true;

        return true;
    }

    /** @return list<string> */
    public function usedConnections(): array
    {
        return array_keys($this->usedConnections);
    }

    /** @param \Closure(): void $cleanup */
    public function defer(\Closure $cleanup): void
    {
        $this->assertOpen();
        $this->cleanups[] = $cleanup;
    }

    public function topologyEpoch(): ?string
    {
        return $this->topologyEpoch;
    }

    public function ownerPid(): int
    {
        return $this->ownerPid;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $first = null;
        foreach (array_reverse($this->cleanups) as $cleanup) {
            try {
                $cleanup->__invoke();
            } catch (\Throwable $error) {
                $first ??= $error;
            }
        }
        $this->cleanups = [];
        if ($first instanceof \Throwable) {
            throw new \RuntimeException('数据库执行单元清理失败', 0, $first);
        }
    }

    public function assertOpen(): void
    {
        if ($this->closed) {
            throw new \LogicException('数据库执行单元已关闭');
        }
    }
}
