<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 只允许宿主仓储构建的单条参数化普通 SELECT。 */
final readonly class SelectQuery
{
    /** @param array<string, mixed>|list<mixed> $params */
    public function __construct(
        public string $sql,
        public array $params = [],
    ) {
        $normalized = trim($sql);
        if (preg_match('/^select\b/i', $normalized) !== 1) {
            throw new \InvalidArgumentException('副本读取只接受普通 SELECT');
        }
        if (str_contains($normalized, ';') || preg_match('/\b(for\s+(?:no\s+key\s+)?(?:update|share)|lock\s+in\s+share\s+mode|into|with|insert|update|delete|replace|merge|call|execute)\b/i', $normalized) === 1) {
            throw new \InvalidArgumentException('副本读取只接受无锁单条 SELECT');
        }
    }
}
