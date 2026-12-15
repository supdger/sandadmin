<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthzVersionValidator;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\VersionedAuthenticator;
use Sandadmin\Infra\Auth\DbalAuthzReader;
use Sandadmin\Infra\Auth\DbalSessionAuthenticator;
use Sandadmin\Infra\Auth\DirectAuthzTrigger;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

/** 生产浏览器会话身份：每条请求重新校验凭证版本并按主库角色权限构造 actor。 */
final readonly class SessionPrincipal implements PrincipalProvider
{
    private function __construct(
        private VersionedAuthenticator $authenticator,
        private Connection $connection,
    ) {
    }

    public static function fromConnection(Connection $connection): self
    {
        $validator = new AuthzVersionValidator(new DbalAuthzReader($connection), new DirectAuthzTrigger());

        return new self(new VersionedAuthenticator(new DbalSessionAuthenticator($connection), $validator), $connection);
    }

    public function resolve(object $request): ?OrgActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || trim($token) === '') {
            return null;
        }
        try {
            $principal = $this->authenticator->authenticate(trim($token));
            $row = $this->connection->fetchAssociative(
                'SELECT id, nickname, dept_id, is_super FROM sand_system_user'
                . ' WHERE id = ? AND status = 1 AND delete_time IS NULL',
                [(int) $principal->id],
            );
            if (!is_array($row)) {
                return null;
            }
            $isSuper = ($row['is_super'] ?? false) === true || OrgSql::int($row['is_super'] ?? null) === 1;
            $session = $this->connection->fetchAssociative(
                'SELECT id, sudo_scope, (sudo_until_time IS NOT NULL AND sudo_until_time > CURRENT_TIMESTAMP) AS has_sudo_window'
                . ' FROM sand_system_session'
                . ' WHERE token_hash = :hash AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['hash' => hash('sha256', trim($token))],
            );
            if (!is_array($session) || !is_numeric($session['id'] ?? null)) {
                return null;
            }
            $sudoWindow = ($session['has_sudo_window'] ?? false) === true || OrgSql::int($session['has_sudo_window'] ?? null) === 1;
            $hasSudo = $sudoWindow && ($session['sudo_scope'] ?? null) === 'general';

            return new OrgActor(
                (int) $principal->id,
                OrgSql::str($row['nickname'] ?? null),
                ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
                $isSuper,
                $isSuper ? ['*'] : $this->permissionCodes((int) $principal->id),
                $hasSudo,
                (int) $session['id'],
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
            if (is_string($code) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
