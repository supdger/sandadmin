<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\File\FileActor;
use Sandadmin\Domain\File\FileActorProvider;
use Sandadmin\Domain\File\FileOrgProvider;
use Webman\Http\Request;

/**
 * 生产文件操作主体：Cookie 校验统一走 Authenticator，权限再按主库
 * 复核角色与超级管理员标记，并绑定可信请求组织。
 */
final readonly class DbalFileActorProvider implements FileActorProvider
{
    public function __construct(
        private Authenticator $authenticator,
        private Connection $connection,
        private FileOrgProvider $orgs,
    ) {
    }

    public function actor(object $request): ?FileActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || trim($token) === '') {
            return null;
        }
        $orgId = $this->orgs->orgId($request);
        if ($orgId === null) {
            return null;
        }

        try {
            $user = $this->authenticator->authenticate($token);
            if (!ctype_digit($user->id)) {
                return null;
            }
            $userId = (int) $user->id;
            $row = $this->connection->fetchAssociative(
                'SELECT is_super FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
                ['id' => $userId],
            );
            if (!is_array($row)) {
                return null;
            }
            $rawSuper = $row['is_super'] ?? false;
            $isSuper = $rawSuper === true || $rawSuper === 1 || $rawSuper === '1' || $rawSuper === 't' || $rawSuper === 'true';

            return new FileActor(
                $userId,
                $isSuper ? ['*'] : $this->permissionCodes($userId),
                $orgId,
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
}
