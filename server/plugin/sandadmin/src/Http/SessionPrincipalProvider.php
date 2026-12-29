<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\MustChangePasswordPolicy;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;

/** 从 RequestContext 或共享数据库会话校验器解析当前后台操作人。 */
final readonly class SessionPrincipalProvider implements PrincipalProvider
{
    private Authenticator $authenticator;

    private RequestContextStore $contexts;

    public function __construct(
        private Connection $connection,
        ?Authenticator $authenticator = null,
        ?RequestContextStore $contexts = null,
    ) {
        $this->authenticator = $authenticator ?? new SessionAuthenticator($connection);
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function resolve(object $request): ?OrgActor
    {
        if (!$request instanceof Request) {
            return null;
        }
        $user = $this->user($request);
        if (!$user instanceof AuthenticatedUser) {
            return null;
        }
        $userId = (int) $user->id;
        if ($userId < 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, nickname, dept_id, is_super, must_change_password'
            . ' FROM sand_system_user'
            . ' WHERE id = :user_id AND status = 1 AND delete_time IS NULL'
            . ' LIMIT 1',
            ['user_id' => $userId],
        );
        if (!is_array($row)) {
            return null;
        }
        if (self::truthy($row['must_change_password'] ?? null)
            && !MustChangePasswordPolicy::allows($request->method(), $request->path())) {
            throw OrgException::passwordChangeRequired();
        }
        $isSuper = self::truthy($row['is_super'] ?? null);

        return new OrgActor(
            $userId,
            OrgSql::str($row['nickname'] ?? ''),
            ($row['dept_id'] ?? null) === null ? null : OrgSql::int($row['dept_id']),
            $isSuper,
            $isSuper ? ['*'] : $this->permissions($userId),
            $user->sessionId,
        );
    }

    private function user(Request $request): ?AuthenticatedUser
    {
        $context = $this->contexts->ensure($request);
        if ($context->user instanceof AuthenticatedUser) {
            return $context->user;
        }
        $token = $request->cookie(SessionCookie::NAME);
        if (!is_string($token)) {
            return null;
        }
        try {
            $user = $this->authenticator->authenticate(trim($token));
        } catch (UnauthenticatedException|SessionExpiredException) {
            return null;
        }
        $this->contexts->set(new RequestContext(
            $user,
            $context->requestId,
            $context->traceId,
            $context->traceState,
            $context->traceFlags,
        ));

        return $user;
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
