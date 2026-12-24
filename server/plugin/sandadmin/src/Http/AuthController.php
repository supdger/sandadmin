<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Module\Auth\AuthLoginException;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Auth\SudoService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use support\Request;
use support\Response;
use Throwable;

/** v1 登录、登出与当前登录人；令牌只进 HttpOnly Cookie，不进响应体。 */
final class AuthController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function captcha(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $data = (new LoginService($kernel->connection, $kernel->users))->createCaptcha();
            $payload = [
                'captcha_id' => $data['captchaId'],
                'image_data_url' => $data['imageDataUrl'],
            ];

            return $this->send(ApiOutcome::ok($payload, $requestId));
        } catch (SnowflakeConfigException|SnowflakeUnavailableException) {
            return $this->send($this->dependency($requestId));
        } catch (Throwable $error) {
            error_log('AuthController::captcha 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    public function verifyCaptcha(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $body = $this->body($request);
            $captchaId = is_string($body['captcha_id'] ?? null) ? $body['captcha_id'] : (is_string($body['captchaId'] ?? null) ? $body['captchaId'] : '');
            $points = [];
            $rawPoints = $body['points'] ?? null;
            if (is_array($rawPoints)) {
                foreach ($rawPoints as $point) {
                    if (is_int($point)) {
                        $points[] = $point;
                    } elseif (is_numeric($point)) {
                        $points[] = (int) $point;
                    }
                }
            }
            $verified = (new LoginService($kernel->connection, $kernel->users))->verifyCaptcha($captchaId, $points);
            if (!$verified) {
                $message = ErrorText::forCode(ErrorCodeRegistry::CAPTCHA_INVALID);

                return $this->send(ApiOutcome::fail(422, ErrorCodeRegistry::CAPTCHA_INVALID, $message, ['captcha' => [$message]], $requestId));
            }

            return $this->send(ApiOutcome::ok(['verified' => true, 'login_ticket' => $captchaId], $requestId));
        } catch (Throwable $error) {
            error_log('AuthController::verifyCaptcha 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    public function login(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $body = $this->body($request);
            $username = is_string($body['username'] ?? null) ? $body['username'] : '';
            $password = is_string($body['password'] ?? null) ? $body['password'] : '';
            $loginTicket = is_string($body['login_ticket'] ?? null) ? $body['login_ticket'] : null;
            if ($loginTicket === null && is_string($body['captchaId'] ?? null)) {
                $loginTicket = $body['captchaId'];
            }
            $agent = $request->header('user-agent');
            $agent = is_string($agent) ? $agent : null;
            $result = (new LoginService($kernel->connection, $kernel->users))->login(
                $username,
                $password,
                $loginTicket,
                ClientIpResolver::clientIp($request),
                $agent !== null ? mb_substr($agent, 0, 64) : null,
                $agent,
            );
            $token = $result['session_token'];
            unset($result['session_token']);
            $userId = $result['user_id'];
            unset($result['user_id']);
            $authenticated = (new SessionAuthenticator($kernel->connection))->authenticate($token);
            $context = $this->contexts->ensure($request);
            $this->contexts->set(new RequestContext(
                $authenticated,
                $context->requestId,
                $context->traceId,
                $context->traceState,
                $context->traceFlags,
            ));
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw new \LogicException('login principal resolution failed');
            }
            $result['user'] = $kernel->users->show($userId, $actor);
            $result['first_setup'] = false;
            $response = $this->send(ApiOutcome::ok($result, $requestId));
            $response->withHeader('Set-Cookie', $this->sessionCookie($token));

            return $response;
        } catch (AuthLoginException $error) {
            return $this->send(ApiOutcome::fail($error->httpStatus, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('AuthController::login 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    public function logout(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $token = $request->cookie(SessionCookie::NAME);
            $actor = $kernel->principal->resolve($request);
            if (!is_string($token) || $actor === null) {
                return $this->send($this->unauthenticated($requestId));
            }
            (new LoginService($kernel->connection, $kernel->users))->logout($token);
            $response = $this->send(ApiOutcome::ok(null, $requestId));
            $response->withHeader('Set-Cookie', $this->expiredSessionCookie());

            return $response;
        } catch (Throwable $error) {
            error_log('AuthController::logout 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    public function sudoConfirm(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $token = $request->cookie(SessionCookie::NAME);
            if (!is_string($token)) {
                return $this->send($this->unauthenticated($requestId));
            }
            $body = $this->body($request);
            $password = is_string($body['password'] ?? null) ? $body['password'] : '';
            $agent = $request->header('user-agent');
            $agent = is_string($agent) ? $agent : null;
            $result = (new SudoService($kernel->connection, new OrgAudit($kernel->connection)))->confirm(
                $token,
                $password,
                $requestId,
                ClientIpResolver::clientIp($request),
                $agent !== null ? mb_substr($agent, 0, 64) : null,
            );

            return $this->send(ApiOutcome::ok($result, $requestId));
        } catch (SessionExpiredException|UnauthenticatedException $error) {
            $message = $error->getMessage() === $error->errorCode()
                ? ErrorText::forCode($error->errorCode())
                : $error->getMessage();

            return $this->send(ApiOutcome::fail($error->httpStatus(), $error->errorCode(), $message, [], $requestId));
        } catch (AuthLoginException $error) {
            $response = $this->send(ApiOutcome::fail($error->httpStatus, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
            if ($error->retryAfterSeconds !== null) {
                return $response->withHeader('Retry-After', (string) max(1, $error->retryAfterSeconds));
            }

            return $response;
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('AuthController::sudoConfirm 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    public function me(Request $request): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if (!$kernel instanceof BizKernel) {
                return $this->send($this->dependency($requestId));
            }
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                return $this->send($this->unauthenticated($requestId));
            }

            return $this->send(ApiOutcome::ok($kernel->users->show($actor->userId, $actor), $requestId));
        } catch (Throwable $error) {
            error_log('AuthController::me 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send($this->unexpected($error, $requestId));
        }
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $this->stringKeys($posted);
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

    private function sessionCookie(string $token): string
    {
        return SessionCookie::NAME . '=' . $token
            . '; Path=' . SessionCookie::PATH
            . '; Max-Age=' . SessionPolicy::absoluteSeconds()
            . '; HttpOnly; SameSite=' . SessionCookie::SAME_SITE
            . ($this->secureCookie() ? '; Secure' : '');
    }

    private function expiredSessionCookie(): string
    {
        return SessionCookie::NAME . '=deleted; Path=' . SessionCookie::PATH
            . '; Max-Age=0; Expires=' . gmdate('D, d M Y H:i:s', 1) . ' GMT'
            . '; HttpOnly; SameSite=' . SessionCookie::SAME_SITE
            . ($this->secureCookie() ? '; Secure' : '');
    }

    private function secureCookie(): bool
    {
        $appEnv = getenv('APP_ENV');
        $origin = function_exists('config') ? config('plugin.sandadmin.security.site_origin', '') : '';
        $originText = is_string($origin) ? strtolower($origin) : '';

        return $appEnv === 'production' || str_starts_with($originText, 'https://');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function dependency(string $requestId): array
    {
        return ApiOutcome::fail(
            503,
            ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE,
            ErrorText::forCode(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE),
            [],
            $requestId,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function unauthenticated(string $requestId): array
    {
        return ApiOutcome::fail(
            401,
            ErrorCodeRegistry::UNAUTHENTICATED,
            ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED),
            [],
            $requestId,
        );
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function unexpected(Throwable $error, string $requestId): array
    {
        if (DatabaseFailure::isConnectionFailure($error)) {
            return $this->dependency($requestId);
        }

        return ApiOutcome::fail(
            500,
            ErrorCodeRegistry::INTERNAL_ERROR,
            ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR),
            [],
            $requestId,
        );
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
