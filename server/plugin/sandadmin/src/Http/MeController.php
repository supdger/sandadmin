<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Module\Org\OrgException;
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

            return ApiOutcome::ok($kernel->users->show($actor->userId), $requestId);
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

            return ApiOutcome::ok($kernel->users->passwordPolicy($actor->userId), $requestId);
        });
    }

    public function changePassword(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $body = $this->body($request);
            $oldPassword = is_string($body['old_password'] ?? null) ? $body['old_password'] : '';
            $newPassword = is_string($body['new_password'] ?? null) ? $body['new_password'] : '';
            $data = $kernel->users->changePassword($actor->userId, $oldPassword, $newPassword, ClientIpResolver::clientIp($request), $this->device($request));
            $sessionToken = preg_match('/\A[0-9a-f]{64}\z/', $data['token']) === 1
                ? $data['token']
                : null;
            // 改密补发的新会话只进 HttpOnly Cookie；响应正文任何时候都不携带可读令牌。
            unset($data['token']);
            $response = $this->send(ApiOutcome::ok($data, $requestId));
            if ($sessionToken !== null) {
                $response->withHeader('Set-Cookie', $this->sessionCookie($sessionToken));
            }

            return $response;
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('MeController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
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

    public function preferences(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return ApiOutcome::ok($kernel->users->preferences($actor->userId), $requestId);
        });
    }

    public function updatePreferences(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return ApiOutcome::ok($kernel->users->updatePreferences($actor->userId, $this->body($request)), $requestId);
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

    /**
     * @param callable(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work
     */
    private function run(Request $request, callable $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::dependency($requestId));
            }

            return $this->send($work($kernel, $request, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('MeController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $posted = $request->post();
        $fromPost = is_array($posted) ? $this->stringKeys($posted) : [];
        if ($fromPost !== []) {
            return $fromPost;
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->stringKeys($decoded) : [];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function device(Request $request): ?string
    {
        $agent = $request->header('user-agent');

        return is_string($agent) ? mb_substr($agent, 0, 64) : null;
    }

    private function sessionCookie(string $token): string
    {
        $secure = getenv('APP_ENV') === 'production'
            || (is_string(config('plugin.sandadmin.security.site_origin', '')) && str_starts_with(strtolower((string) config('plugin.sandadmin.security.site_origin', '')), 'https://'));

        return SessionCookie::NAME . '=' . $token
            . '; Path=' . SessionCookie::PATH
            . '; Max-Age=' . SessionPolicy::absoluteSeconds()
            . '; HttpOnly; SameSite=' . SessionCookie::SAME_SITE
            . ($secure ? '; Secure' : '');
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
