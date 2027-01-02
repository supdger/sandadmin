<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;

/** 按 docs/deploy-production.md 授权的临时 MySQL 账号：只有业务库权限，没有任何全局权限。 */
final class RestrictedMysqlAccount
{
    private function __construct(
        private readonly Connection $admin,
        private readonly string $account,
        public readonly string $url,
    ) {
    }

    /** $url 是管理账号的连接串；返回的 url 只换掉账号口令。 */
    public static function create(Connection $admin, string $url): self
    {
        $user = 'sand_app_' . bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(16));
        $database = $admin->fetchOne('SELECT DATABASE()');
        $restricted = preg_replace('~://[^@/]*@~', '://' . $user . ':' . $password . '@', $url, 1, $replaced);
        if (!is_string($database) || !is_string($restricted) || $replaced !== 1) {
            throw new \RuntimeException('测试连接串缺少账号或库名');
        }
        $account = $admin->quote($user) . "@'%'";
        $admin->executeStatement('CREATE USER ' . $account . ' IDENTIFIED BY ' . $admin->quote($password));
        $self = new self($admin, $account, $restricted);
        try {
            $admin->executeStatement('GRANT ALL PRIVILEGES ON `' . str_replace('`', '``', $database) . '`.* TO ' . $account);
        } catch (\Throwable $error) {
            $self->drop();
            throw $error;
        }

        return $self;
    }

    public function drop(): void
    {
        $this->admin->executeStatement('DROP USER IF EXISTS ' . $this->account);
    }
}
