<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 已验证的数据库访问主体；只保存稳定主体键，不保存请求态或会话态。 */
final readonly class VerifiedDatabaseSubject
{
    private function __construct(
        public string $subjectKey,
        public int $userId,
    ) {
        if ($subjectKey === '' || strlen($subjectKey) > 128) {
            throw new \InvalidArgumentException('数据库访问主体键非法');
        }
    }

    public static function forUser(int $userId): self
    {
        if ($userId <= 0) {
            throw new \InvalidArgumentException('数据库访问主体必须指向已验证用户');
        }

        return new self('user:' . $userId, $userId);
    }
}
