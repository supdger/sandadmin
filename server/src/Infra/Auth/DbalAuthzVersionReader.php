<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthzVersionReader;

/** 从 sand_system_user 读取权威权限版本；软删、停用或非数字主体一律视为不存在。 */
final class DbalAuthzVersionReader implements AuthzVersionReader
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function currentVersion(string $userId): ?int
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $userId) !== 1) {
            return null;
        }
        $id = (int) $userId;
        if ((string) $id !== $userId) {
            return null;
        }
        $raw = $this->connection->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
            ['id' => $id],
        );

        return is_numeric($raw) ? (int) $raw : null;
    }
}
