<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpBucket;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Setup\SetupException;
use Sandadmin\Module\Setup\SetupRateLimiter;
use Sandadmin\Module\Setup\SetupService;
use support\Request;
use support\Response;

/** 首次网页安装向导；只在未安装状态开放，写接口强制校验自定义安全头、IP 限流与一次性安装令牌。 */
final class SetupController
{
    private readonly RequestContextStore $contexts;

    private readonly SetupService $setup;

    private readonly CsrfConfig $csrf;

    private readonly SetupRateLimiter $rateLimiter;

    /** @var \Closure(Request): string */
    private readonly \Closure $ipOf;

    /**
     * @param null|\Closure(Request): string $ipOf 测试注入客户端 IP 解析器
     */
    public function __construct(
        ?RequestContextStore $contexts = null,
        ?SetupService $setup = null,
        ?CsrfConfig $csrf = null,
        ?SetupRateLimiter $rateLimiter = null,
        ?\Closure $ipOf = null,
    ) {
        $this->contexts = $contexts ?? new RequestContextStore();
        $this->setup = $setup ?? SetupService::runtime();
        $this->csrf = $csrf ?? CsrfConfig::fromConfig();
        $this->rateLimiter = $rateLimiter ?? SetupRateLimiter::forServerRoot($this->setup->serverRoot());
        $this->ipOf = $ipOf ?? static fn (Request $request): string => ClientIpResolver::clientIp($request);
    }

    public function status(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        if (!$this->hasWriteMarker($request)) {
            return $this->rejectUntrustedRequest($requestId);
        }
        try {
            $blocked = $this->guardDbProbe($request, $requestId);
            if ($blocked instanceof Response) {
                return $blocked;
            }

            return $this->send(ApiOutcome::ok($this->setup->status(), $requestId));
        } catch (SetupException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (\Throwable $error) {
            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    public function envCheck(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        if (!$this->hasWriteMarker($request)) {
            return $this->rejectUntrustedRequest($requestId);
        }
        try {
            $blocked = $this->guardDbProbe($request, $requestId);
            if ($blocked instanceof Response) {
                return $blocked;
            }

            return $this->send(ApiOutcome::ok($this->setup->environmentCheck(), $requestId));
        } catch (SetupException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (\Throwable $error) {
            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** 未落锁但存在既有配置时，必须经过 IP 限流与一次性安装令牌校验才允许探测数据库。 */
    private function guardDbProbe(Request $request, string $requestId): ?Response
    {
        if (!$this->setup->needsDbProbe()) {
            return null;
        }
        $ip = ClientIpBucket::normalize(($this->ipOf)($request));
        $limit = $this->rateLimiter->consume($ip);
        if (!$limit['allowed']) {
            return $this->rejectRateLimited($requestId, $limit['retry_after']);
        }
        $this->setup->verifySetupToken($this->extractSetupToken($request, []));

        return null;
    }

    public function testDb(Request $request): Response
    {
        return $this->writeAction($request, false);
    }

    public function install(Request $request): Response
    {
        return $this->writeAction($request, true);
    }

    private function writeAction(Request $request, bool $install): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            if (!$this->hasWriteMarker($request)) {
                return $this->rejectUntrustedRequest($requestId);
            }
            $ip = ClientIpBucket::normalize(($this->ipOf)($request));
            $limit = $this->rateLimiter->consume($ip);
            if (!$limit['allowed']) {
                return $this->rejectRateLimited($requestId, $limit['retry_after']);
            }
            $body = $request->post();
            if (!is_array($body)) {
                $body = [];
            }
            /** @var array<string, mixed> $body */
            $token = $this->extractSetupToken($request, $body);
            $this->setup->verifySetupToken($token);

            $data = $install
                ? $this->setup->install($body)
                : $this->setup->testDatabase($body);

            return $this->send(ApiOutcome::ok($data, $requestId));
        } catch (SetupException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (\Throwable $error) {
            error_log('SetupController error ' . $error::class);

            return $this->send(ApiOutcome::unexpected($error, $requestId));
        }
    }

    /** @param array<string, mixed> $body */
    private function extractSetupToken(Request $request, array $body): string
    {
        $header = $request->header('x-setup-token');
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }
        $field = $body['setup_token'] ?? '';

        return is_string($field) ? trim($field) : '';
    }

    private function rejectUntrustedRequest(string $requestId): Response
    {
        $rejected = ApiOutcome::fail(
            403,
            ErrorCodeRegistry::CSRF_REJECTED,
            ErrorText::forCode(ErrorCodeRegistry::CSRF_REJECTED),
            [],
            $requestId,
        );

        return new Response(403, [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Request-Id' => $requestId,
        ], (string) json_encode($rejected['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function rejectRateLimited(string $requestId, int $retryAfter): Response
    {
        $rejected = ApiOutcome::fail(
            429,
            ErrorCodeRegistry::RATE_LIMITED,
            ErrorText::detail('setup_rate_limited'),
            [],
            $requestId,
        );

        return new Response(429, [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Request-Id' => $requestId,
            'Retry-After' => (string) max(1, $retryAfter),
        ], (string) json_encode($rejected['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function hasWriteMarker(Request $request): bool
    {
        $value = $request->header($this->csrf->requiredHeaderName);
        if (!is_string($value)) {
            return false;
        }
        $expected = $this->csrf->requiredHeaderValue;

        return $expected === null || $value === $expected;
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
