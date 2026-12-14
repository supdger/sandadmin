<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Security\DbalMfaStore;
use Sandadmin\Infra\Security\SystemSecurityClock;
use Sandadmin\Module\Auth\AuthLoginException;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Org\OrgException;
use support\Request;
use support\Response;
use Throwable;

/** 平台后台账号登录、验证码、登出与 legacy 个人偏好入口；不接 SandIAM 产品用户。 */
final class AuthController
{
    public function captcha(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $data = $this->loginService($kernel)->createCaptcha(ClientIpResolver::clientIp($request));

            return $this->envelope($request, true, $data, 'ok', $requestId);
        });
    }

    public function verifyCaptcha(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $body = RequestBody::parse($request);
            $captchaId = is_string($body['captchaId'] ?? null) ? $body['captchaId'] : '';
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
            if (!$this->loginService($kernel)->verifyCaptcha($captchaId, $points, ClientIpResolver::clientIp($request))) {
                return $this->envelopeError($request, 4001, 'CAPTCHA_INVALID', ErrorText::detail('captcha_verify_failed'), ['points' => [ErrorText::detail('captcha_verify_failed')]], $requestId, 422);
            }

            return $this->envelope($request, true, ['verified' => true, 'login_ticket' => $captchaId], 'ok', $requestId);
        });
    }

    public function login(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $body = RequestBody::parse($request);
            $username = is_string($body['username'] ?? null) ? $body['username'] : '';
            $password = is_string($body['password'] ?? null) ? $body['password'] : '';
            $captchaId = is_string($body['captchaId'] ?? null) ? $body['captchaId'] : null;
            $loginTicket = is_string($body['login_ticket'] ?? null) ? $body['login_ticket'] : null;
            $captchaId ??= $loginTicket;
            $mfaTicket = is_string($body['mfa_ticket'] ?? null) ? $body['mfa_ticket'] : null;
            $secondFactorCode = is_string($body['second_factor_code'] ?? null) ? $body['second_factor_code'] : null;
            $answer = [];
            $rawAnswer = $body['captchaAnswer'] ?? null;
            if (is_array($rawAnswer)) {
                foreach ($rawAnswer as $point) {
                    if (is_numeric($point)) {
                        $answer[] = (int) $point;
                    }
                }
            }
            $agent = $request->header('user-agent');
            $result = $this->loginService($kernel)->login(
                $username,
                $password,
                $captchaId,
                $answer === [] ? null : $answer,
                $mfaTicket,
                $secondFactorCode,
                ClientIpResolver::clientIp($request),
                is_string($agent) ? mb_substr($agent, 0, 64) : null,
                is_string($agent) ? $agent : null,
            );
            $token = is_string($result['session_token'] ?? null) ? $result['session_token'] : null;
            unset($result['session_token']);
            $response = $this->envelope($request, true, $result, ErrorText::detail('login_success'), $requestId);
            if ($token !== null) {
                $response->withHeader('Set-Cookie', $this->sessionCookie($token));
            }

            return $response;
        });
    }

    public function refresh(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            $token = $request->cookie(SessionCookie::NAME);
            if ($actor === null || !is_string($token)) {
                throw OrgException::unauthenticated();
            }
            $newToken = bin2hex(random_bytes(32));
            $agent = $request->header('user-agent');
            $kernel->users->rotateSession(
                $actor->userId,
                trim($token),
                $newToken,
                ClientIpResolver::clientIp($request),
                is_string($agent) ? mb_substr($agent, 0, 64) : null,
            );
            $response = $this->envelope($request, true, [
                'token_type' => 'Bearer',
                'expires_in' => SessionPolicy::absoluteSeconds(),
            ], ErrorText::detail('session_refreshed'), $requestId);
            $response->withHeader('Set-Cookie', $this->sessionCookie($newToken));

            return $response;
        });
    }

    public function logout(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            $token = $request->cookie(SessionCookie::NAME);
            if ($actor === null || !is_string($token)) {
                throw OrgException::unauthenticated();
            }
            $this->loginService($kernel)->logout($token);
            $response = $this->envelope($request, true, null, ErrorText::detail('logout_success'), $requestId);
            $response->withHeader('Set-Cookie', $this->expiredSessionCookie());

            return $response;
        });
    }

    public function passwordPolicy(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $kernel->users->refreshPasswordExpiration($actor->userId);

            return $this->envelope($request, true, $kernel->users->passwordPolicy($actor->userId), 'ok', $requestId);
        });
    }

    public function forceChangePassword(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }
            $body = RequestBody::parse($request);
            $rawOld = $body['old_password'] ?? $body['oldPassword'] ?? null;
            $rawNew = $body['new_password'] ?? $body['newPassword'] ?? null;
            $oldPassword = is_string($rawOld) ? $rawOld : '';
            $newPassword = is_string($rawNew) ? $rawNew : '';
            $agent = $request->header('user-agent');
            $result = $kernel->users->changePassword(
                $actor->userId,
                $oldPassword,
                $newPassword,
                ClientIpResolver::clientIp($request),
                is_string($agent) ? mb_substr($agent, 0, 64) : null,
            );
            $token = $result['token'];
            unset($result['token']);
            $response = $this->envelope($request, true, $result, ErrorText::detail('password_changed'), $requestId);
            $response->withHeader('Set-Cookie', $this->sessionCookie($token));

            return $response;
        });
    }

    public function preferences(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return $this->envelope($request, true, $kernel->users->preferences($actor->userId), 'ok', $requestId);
        });
    }

    public function updatePreferences(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, string $requestId) use ($request): Response {
            $actor = $kernel->principal->resolve($request);
            if ($actor === null) {
                throw OrgException::unauthenticated();
            }

            return $this->envelope($request, true, $kernel->users->updatePreferences($actor->userId, RequestBody::parse($request)), ErrorText::detail('preferences_saved'), $requestId);
        });
    }

    private function loginService(BizKernel $kernel): LoginService
    {
        $database = ProcessDatabase::fromWebman();
        if ($database === null) {
            throw new \RuntimeException('security_database_missing');
        }
        $mfa = new MfaService(new DbalMfaStore($database), new Crypto(EnvKeyProvider::fromEnv()), new SystemSecurityClock());

        return new LoginService($kernel->connection, $kernel->users, $mfa);
    }

    /** @param \Closure(BizKernel, string): Response $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = (new RequestContextStore())->ensure($request)->requestId;
        try {
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                throw new \RuntimeException('security_database_missing');
            }

            /** @var Response $response */
            $response = $work->__invoke(BizKernel::fromConnection($database->dbal()), $requestId);

            return $response;
        } catch (AuthLoginException $error) {
            return $this->envelopeError($request, $error->legacyCode, $error->contractCode, $error->getMessage(), $error->fields, $requestId, $error->httpStatus);
        } catch (OrgException $error) {
            return $this->envelopeError($request, 4003, $error->errorCode, $error->getMessage(), $error->fields, $requestId, $error->status);
        } catch (Throwable $error) {
            error_log('AuthController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->envelopeError($request, 5000, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId, 500);
        }
    }

    private function isLegacy(Request $request): bool
    {
        return !str_starts_with($request->path(), '/api/admin/v1/');
    }

    /** @param array<string, mixed>|null $data */
    private function envelope(Request $request, bool $success, mixed $data, string $message, string $requestId): Response
    {
        if ($this->isLegacy($request)) {
            return $this->send(200, [
                'code' => 200,
                'message' => $message,
                'data' => $data,
                'request_id' => $requestId,
            ]);
        }

        return $this->send(200, [
            'code' => ErrorCodeRegistry::OK,
            'message' => ErrorText::detail('operation_success'),
            'data' => $data,
            'request_id' => $requestId,
        ]);
    }

    /** @param array<string, list<string>> $fields */
    private function envelopeError(Request $request, int $legacyCode, string $contractCode, string $message, array $fields, string $requestId, int $status): Response
    {
        if ($this->isLegacy($request)) {
            return $this->send($status, [
                'code' => $legacyCode,
                'message' => $message,
                'data' => null,
                'fields' => $fields === [] ? new \stdClass() : $fields,
                'request_id' => $requestId,
            ]);
        }

        return $this->send($status, [
            'code' => $contractCode,
            'message' => $message,
            'fields' => $fields === [] ? new \stdClass() : $fields,
            'request_id' => $requestId,
        ]);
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
        $origin = function_exists('config') ? config('security.site_origin', '') : '';
        $originText = is_string($origin) ? strtolower($origin) : '';

        return $appEnv === 'production' || str_starts_with($originText, 'https://');
    }

    /** @param array<string, mixed> $body */
    private function send(int $status, array $body): Response
    {
        $requestId = $body['request_id'] ?? '';

        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
