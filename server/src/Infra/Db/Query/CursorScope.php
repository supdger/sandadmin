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
    ) {
        if ($operation === '' || $userId <= 0 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('游标范围不合法');
        }
    }

    public function digest(): string
    {
        $payload = json_encode([
            'operation' => $this->operation,
            'user_id' => $this->userId,
            'dept_id' => $this->deptId,
            'unread_only' => $this->unreadOnly,
            'limit' => $this->limit,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException('游标范围编码失败');
        }

        return hash('sha256', $payload);
    }
}
