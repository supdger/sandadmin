<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Announcement;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\SessionCookie;
use Webman\Http\Request;

/** 正式宿主操作人：统一会话 Cookie 认证后，按启用账号与启用角色补齐部门、权限和超管标记。 */
final readonly class SessionAnnouncementActorProvider implements AnnouncementActorProvider
{
    public function __construct(
        private Authenticator $authenticator,
        private Connection $connection,
    ) {
    }

    public function actor(object $request): ?AnnouncementActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || trim($token) === '') {
            return null;
        }

        try {
            $user = $this->authenticator->authenticate($token);
            if (!ctype_digit($user->id)) {
                return null;
            }
            $userId = (int) $user->id;
            $row = $this->connection->fetchAssociative(
                'SELECT nickname, dept_id, is_super FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
                ['id' => $userId],
            );
            if (!is_array($row)) {
                return null;
            }
            $isSuper = self::truthy($row['is_super'] ?? null);
            $deptId = is_numeric($row['dept_id'] ?? null) ? (int) $row['dept_id'] : null;
            $name = is_string($row['nickname'] ?? null) && $row['nickname'] !== '' ? (string) $row['nickname'] : (string) $userId;

            return new AnnouncementActor(
                $userId,
                $name,
                $deptId,
                $isSuper ? ['*'] : $this->permissionCodes($userId),
                $isSuper,
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function permissionCodes(int $userId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = ?',
            [$userId],
        );
        $codes = [];
        foreach ($rows as $code) {
            if (is_string($code) && $code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
