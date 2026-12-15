<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

/** 从服务端会话表解析当前后台操作人；令牌只认 HttpOnly 会话 Cookie。 */
final readonly class SessionPrincipalProvider implements PrincipalProvider
{
    public function __construct(private Connection $connection)
    {
    }

    public function resolve(object $request): ?OrgActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        $dialect = SqlDialect::fromConnection($this->connection);
        $adminIdle = $dialect->intervalExpression(30, 'minutes');
        $normalIdle = $dialect->intervalExpression(120, 'minutes');
        $absoluteLife = $dialect->intervalExpression(12, 'hours');
        $row = $this->connection->fetchAssociative(
            'SELECT u.id, u.nickname, u.dept_id, u.is_super'
            . ' FROM sand_system_session s'
            . ' INNER JOIN sand_system_user u ON u.id = s.user_id'
            . ' WHERE s.token_hash = :token_hash'
            . ' AND s.revoked_time IS NULL'
            . ' AND s.expire_time > CURRENT_TIMESTAMP'
            . ' AND s.create_time > CURRENT_TIMESTAMP - ' . $absoluteLife
            . ' AND ('
            . ' ((u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $adminIdle . ')'
            . ' OR (NOT (u.is_super OR u.is_admin) AND s.last_active_time > CURRENT_TIMESTAMP - ' . $normalIdle . ')'
            . ' )'
            . ' AND u.status = 1'
            . ' AND u.delete_time IS NULL'
            . ' LIMIT 1',
            ['token_hash' => hash('sha256', $token)],
        );
        if (!is_array($row)) {
            return null;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET last_active_time = CURRENT_TIMESTAMP'
            . ' WHERE token_hash = :token_hash AND revoked_time IS NULL',
            ['token_hash' => hash('sha256', $token)],
        );
        $userId = OrgSql::int($row['id'] ?? null);
        if ($userId < 1) {
            return null;
        }
        $isSuper = self::truthy($row['is_super'] ?? null);

        return new OrgActor(
            $userId,
            OrgSql::str($row['nickname'] ?? ''),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $isSuper,
            $isSuper ? ['*'] : $this->permissions($userId),
        );
    }

    /** @return list<string> */
    private function permissions(int $userId): array
    {
        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT rp.permission_code'
            . ' FROM sand_system_user_role ur'
            . ' INNER JOIN sand_system_role r ON r.id = ur.role_id AND r.status = 1'
            . ' INNER JOIN sand_system_role_permission rp ON rp.role_id = r.id'
            . ' WHERE ur.user_id = :user_id'
            . ' ORDER BY rp.permission_code ASC',
            ['user_id' => $userId],
        );

        $permissions = [];
        foreach ($rows as $row) {
            if (is_string($row) && $row !== '') {
                $permissions[] = $row;
            }
        }

        return array_values(array_unique($permissions));
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
