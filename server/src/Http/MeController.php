<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Infra\Tenancy\OrgMembershipStore;
use Sandadmin\Module\Org\OrgSql;
use support\Request;
use support\Response;
use Throwable;

/** 当前登录人与侧栏菜单。开发本机登录时返回超级管理员。 */
final class MeController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function me(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            $kernel->users->refreshPasswordExpiration($actor->userId);
            $payload = $kernel->users->showSelf($actor->userId);
            $org = (new OrgContextStore())->requireCurrent()->org();
            $currentOrgId = $org->orgId();
            $rows = (new OrgMembershipStore($kernel->connection))->memberships($actor->userId);
            $organizations = [];
            foreach ($rows as $row) {
                $organizations[] = [
                    'org_id' => (string) $row['org_id'],
                    'org_name' => $row['org_name'],
                    'status' => $row['org_status'] === 1 && $row['member_status'] === 1 ? 'enabled' : 'disabled',
                    'is_default' => $row['is_default'],
                ];
            }
            $payload['current_org_id'] = $currentOrgId === null ? null : (string) $currentOrgId;
            $payload['organizations'] = $organizations;

            return ApiOutcome::ok($payload, $requestId);
        });
    }

    public function profile(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return ApiOutcome::ok($kernel->users->profile($actor->userId), $requestId);
        });
    }

    public function passwordPolicy(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            $kernel->users->refreshPasswordExpiration($actor->userId);

            return ApiOutcome::ok($kernel->users->passwordPolicy($actor->userId), $requestId);
        });
    }

    public function changePassword(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $body = $this->body($request);
            $oldPassword = is_string($body['old_password'] ?? null) ? $body['old_password'] : '';
            $newPassword = is_string($body['new_password'] ?? null) ? $body['new_password'] : '';

            $result = $kernel->users->changePassword($actor->userId, $oldPassword, $newPassword, ClientIpResolver::clientIp($request), $this->device($request));
            $token = $result['token'];
            unset($result['token']);
            $outcome = ApiOutcome::ok($result, $requestId);
            $outcome['headers'] = ['Set-Cookie' => $this->sessionCookie($token)];

            return $outcome;
        });
    }

    public function updateProfile(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return ApiOutcome::ok(
                $kernel->users->updateProfile($actor->userId, $this->body($request), $actor, $requestId, ClientIpResolver::clientIp($request), $this->device($request)),
                $requestId,
            );
        });
    }

    public function menus(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return ApiOutcome::ok([
                'menu_version' => $kernel->menus->loadTree(null, null)['menu_version'],
                'items' => $kernel->menus->mergeSidebar($kernel->menus->sidebarItems($actor)),
            ], $requestId);
        });
    }


    public function sessions(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, device_label, location, ip, user_agent, create_time, last_active_time, expire_time FROM sand_system_session WHERE user_id = ? AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP ORDER BY last_active_time DESC, id DESC',
                [$actor->userId],
            );
            $items = [];
            foreach ($rows as $row) {
                $id = OrgSql::int($row['id'] ?? null);
                $items[] = [
                    'id' => (string) $id,
                    'device_label' => OrgSql::str($row['device_label'] ?? null),
                    'location' => OrgSql::str($row['location'] ?? null),
                    'ip' => OrgSql::str($row['ip'] ?? null),
                    'user_agent' => OrgSql::str($row['user_agent'] ?? null),
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                    'last_active_time' => OrgSql::time($row['last_active_time'] ?? null),
                    'expire_time' => OrgSql::time($row['expire_time'] ?? null),
                    'current' => $actor->sessionId === $id,
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function deleteSession(Request $request, string $session_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($session_id): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $id = preg_match('/^\d+$/', $session_id) === 1 ? (int) $session_id : 0;
            if ($id <= 0) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
            }
            if ($actor->sessionId === $id) {
                return ApiOutcome::fail(400, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::detail('session_current_forbidden'), [], $requestId);
            }
            $affected = $kernel->connection->executeStatement(
                'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'logout\' WHERE id = ? AND user_id = ? AND revoked_time IS NULL',
                [$id, $actor->userId],
            );
            if ($affected !== 1) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
            }

            return ApiOutcome::ok(['removed' => true], $requestId);
        });
    }

    public function deleteOtherSessions(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $affected = $kernel->connection->executeStatement(
                'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'logout\' WHERE user_id = ? AND id <> ? AND revoked_time IS NULL',
                [$actor->userId, $actor->sessionId ?? 0],
            );

            return ApiOutcome::ok(['removed' => $affected], $requestId);
        });
    }


    /**
     * @param callable(BizKernel, Request, string): array{status: int, body: array<string, mixed>, headers?: array<string, string>} $work
     */
    private function run(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
            }

            return $this->send($work($kernel, $request, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('MeController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        return RequestBody::parse($request);
    }

    private function device(Request $request): ?string
    {
        $agent = $request->header('user-agent');

        return is_string($agent) ? mb_substr($agent, 0, 64) : null;
    }

    /** @param array{status: int, body: array<string, mixed>, headers?: array<string, string>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''];
        foreach (($outcome['headers'] ?? []) as $name => $value) {
            $headers[$name] = $value;
        }

        return new Response(
            $outcome['status'],
            $headers,
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function sessionCookie(string $token): string
    {
        $appEnv = getenv('APP_ENV');
        $origin = function_exists('config') ? config('security.site_origin', '') : '';
        $secure = $appEnv === 'production' || (is_string($origin) && str_starts_with(strtolower($origin), 'https://'));

        return SessionCookie::NAME . '=' . $token
            . '; Path=' . SessionCookie::PATH
            . '; Max-Age=' . SessionPolicy::absoluteSeconds() . '; HttpOnly; SameSite=' . SessionCookie::SAME_SITE
            . ($secure ? '; Secure' : '');
    }
}
