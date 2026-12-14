<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Query;

/** 游标允许复用的请求范围；主体、筛选和页大小变化都会得到不同摘要。 */
final readonly class CursorScope
{
    public function __construct(
        public string $operation,
        public int $userId,
        public ?int $deptId,
        public bool $unreadOnly,
        public int $limit,
        public ?\DateTimeImmutable $cutoffTime = null,
    ) {
        if ($operation === '' || $userId <= 0 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('invalid cursor range');
        }
    }

    public function withCutoff(\DateTimeImmutable $cutoffTime): self
    {
        return new self($this->operation, $this->userId, $this->deptId, $this->unreadOnly, $this->limit, $cutoffTime);
    }

    public function cutoffTimeText(): string
    {
        if (!$this->cutoffTime instanceof \DateTimeImmutable) {
            throw new \InvalidArgumentException('cursor cutoff is missing');
        }

        return $this->cutoffTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** 解码时以负载内截止重算摘要；编码必须由 withCutoff 提供同一截止。 */
    public function digest(?string $cutoffTime = null): string
    {
        $payload = json_encode([
            'operation' => $this->operation,
            'user_id' => $this->userId,
            'dept_id' => $this->deptId,
            'unread_only' => $this->unreadOnly,
            'limit' => $this->limit,
            'cutoff_time' => $cutoffTime ?? $this->cutoffTimeText(),
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException('cursor range encoding failed');
        }

        return hash('sha256', $payload);
    }
}
