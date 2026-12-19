<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Stream\StreamPermissionProbe;

/** 流式权限复查：按用户编号读取 authz_version，取不到一律按撤权断开。 */
final readonly class AiStreamProbe implements StreamPermissionProbe
{
    public function __construct(private Connection $connection)
    {
    }

    public function authzVersion(string $subject): ?int
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/', $subject) !== 1) {
            return null;
        }
        $value = $this->connection->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = :id AND delete_time IS NULL AND status = 1',
            ['id' => (int) $subject],
        );

        return is_numeric($value) ? (int) $value : null;
    }
}
