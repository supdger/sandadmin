<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 数据库租约凭证：owner/token/fence 三件套加数据库算出的排他截止。
 * 本地截止用单调时钟保守扣 250ms——持有人本地时间只会提前拒绝，
 * 绝不把已过期租约当成有效。
 */
final class DatabaseLease
{
    private const LOCAL_SAFETY_MS = 250;

    private function __construct(
        private readonly LockResource $resource,
        private readonly string $ownerId,
        private readonly string $token,
        private readonly int $fenceToken,
        private readonly float $localDeadline,
        private readonly int $ttlMs,
        private readonly ?string $sessionGeneration,
    ) {
    }

    public static function create(
        LockResource $resource,
        string $ownerId,
        string $token,
        int $fenceToken,
        int $ttlMs,
        float $monotonicNow,
        ?string $sessionGeneration = null,
    ): self {
        if (strlen($token) !== 32) {
            throw new \InvalidArgumentException('数据库租约 token 必须恰 32 字节');
        }
        if ($fenceToken <= 0) {
            throw new \InvalidArgumentException('数据库租约 fence 必须为正');
        }

        return new self(
            $resource,
            $ownerId,
            $token,
            $fenceToken,
            $monotonicNow + ($ttlMs - self::LOCAL_SAFETY_MS) / 1000.0,
            $ttlMs,
            $sessionGeneration,
        );
    }

    public function resource(): LockResource
    {
        return $this->resource;
    }

    public function ownerId(): string
    {
        return $this->ownerId;
    }

    public function token(): string
    {
        return $this->token;
    }

    public function fenceToken(): int
    {
        return $this->fenceToken;
    }

    public function ttlMs(): int
    {
        return $this->ttlMs;
    }

    /** 授租时绑定的物理主库会话代次；无代次的凭证不得通过 fencing。 */
    public function sessionGeneration(): ?string
    {
        return $this->sessionGeneration;
    }

    /** 本地保守截止（已扣 250ms）；过期后不得续租，受保护写入必须已结束。 */
    public function expired(float $monotonicNow): bool
    {
        return $monotonicNow >= $this->localDeadline;
    }

    /** 到期前提前续租窗口：剩余不足 1/3 TTL 且尚未到期时触发续租。 */
    public function shouldRenew(float $monotonicNow): bool
    {
        if ($this->expired($monotonicNow)) {
            return false;
        }
        $renewLeadSeconds = max(1.0, ($this->ttlMs / 1000.0) / 3.0);

        return $monotonicNow >= ($this->localDeadline - $renewLeadSeconds);
    }

    public function localDeadline(): float
    {
        return $this->localDeadline;
    }
}
