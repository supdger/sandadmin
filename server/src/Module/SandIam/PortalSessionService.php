<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/** SandIAM 产品用户门户会话；Cookie 令牌只存哈希，绝不碰平台后台会话。 */
final class PortalSessionService
{
    public const COOKIE_NAME = '__Host-sandiam_session';
    private const SESSION_TTL_SECONDS = 43200;

    public function __construct(
        private readonly SandIamStore $store,
        private readonly PasswordUserService $users,
    ) {
    }

    /** @return array{user:array<string,mixed>,tenant:array<string,mixed>,session:array<string,mixed>,session_token:string} */
    public function login(string $tenantCode, string $loginName, string $password): array
    {
        $verified = $this->users->verifyPasswordLogin($tenantCode, $loginName, $password);
        $token = 'siam_ps_' . bin2hex(random_bytes(32));
        $session = $this->store->createPortalSession(
            IamSql::int($verified['tenant']['id']),
            IamSql::int($verified['user']['id']),
            $this->users->tokenHash($token),
            self::SESSION_TTL_SECONDS,
            IamSql::str($verified['auth_time']),
        );

        return ['user' => $verified['user'], 'tenant' => $verified['tenant'], 'session' => $session, 'session_token' => $token];
    }

    /** @return array{user:array<string,mixed>,tenant:array<string,mixed>,session:array<string,mixed>} */
    public function authenticate(string $token): array
    {
        $session = $this->store->portalSessionByHash($this->users->tokenHash($token));
        if ($session === null || IamSql::str($session['state']) !== 'active' || IamSql::timeStamp($session['expire_time']) <= time()) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_login_state_stale'));
        }
        $tenant = $this->store->tenantById(IamSql::int($session['tenant_id']));
        if ($tenant === null || IamSql::int($tenant['status']) !== 1) {
            throw SandIamException::unauthorized(ErrorText::detail('iam_tenant_unavailable'));
        }
        $user = $this->store->endUserById(IamSql::int($session['user_id']));
        if ($user === null || IamSql::str($user['state']) !== 'active') {
            throw SandIamException::unauthorized(ErrorText::detail('iam_user_unavailable'));
        }
        $this->store->touchPortalSession(IamSql::int($session['id']));

        return ['user' => $user, 'tenant' => $tenant, 'session' => $session];
    }

    public function logout(string $token): void
    {
        $session = $this->store->portalSessionByHash($this->users->tokenHash($token));
        if ($session !== null) {
            $this->store->offlinePortalSession(IamSql::int($session['id']), IamSql::int($session['user_id']));
        }
    }

    /**
     * @return array{sessions:list<array<string,mixed>>,authorized_apps:list<array<string,mixed>>}
     */
    public function securityCenter(int $userId, int $currentSessionId): array
    {
        $sessions = [];
        foreach ($this->store->activePortalSessions($userId) as $row) {
            if (IamSql::timeStamp($row['expire_time']) <= time()) {
                continue;
            }
            $sessions[] = [
                'id' => (string) IamSql::int($row['id']),
                'is_current' => IamSql::int($row['id']) === $currentSessionId,
                'auth_time' => IamSql::str($row['auth_time']),
                'last_seen_time' => ($row['last_seen_time'] ?? null) === null ? null : IamSql::str($row['last_seen_time']),
                'expire_time' => IamSql::str($row['expire_time']),
            ];
        }
        $apps = [];
        foreach ($this->store->activeConsentsByUser($userId) as $row) {
            $apps[] = [
                'id' => (string) IamSql::int($row['id']),
                'application_id' => (string) IamSql::int($row['application_id']),
                'client_id' => IamSql::str($row['client_id']),
                'name' => IamSql::str($row['application_name']),
                'scope' => IamSql::str($row['scope']),
                'create_time' => IamSql::str($row['create_time']),
                'update_time' => IamSql::str($row['update_time']),
            ];
        }

        return ['sessions' => $sessions, 'authorized_apps' => $apps];
    }

    public function offlineSession(int $userId, int $sessionId): void
    {
        if (!$this->store->offlinePortalSession($sessionId, $userId)) {
            throw SandIamException::invalidRequest(ErrorText::detail('iam_session_unavailable'));
        }
    }

    public function revokeConsent(int $userId, int $consentId): void
    {
        $this->store->connection()->transactional(function () use ($userId, $consentId): void {
            $this->store->lockEndUser($userId);
            $consent = $this->store->revokeUserConsent($consentId, $userId);
            if ($consent === null) {
                throw SandIamException::invalidRequest(ErrorText::detail('iam_consent_unavailable'));
            }
            $this->store->consumeApplicationCodes($userId, IamSql::int($consent['application_id']));
            $this->store->revokeUserApplicationFamilies($userId, IamSql::int($consent['application_id']), 'consent_revoked');
        });
    }
}
