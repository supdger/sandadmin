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

    /** 插件主体由内核注册表核验后注入，插件自身不能选择或伪造该键。 */
    public static function forPlugin(string $plugin): self
    {
        if (preg_match('/^sand-[a-z0-9][a-z0-9-]{0,62}$/', $plugin) !== 1) {
            throw new \InvalidArgumentException('插件数据库访问主体非法');
        }

        return new self('plugin:' . $plugin, 0);
    }
}
