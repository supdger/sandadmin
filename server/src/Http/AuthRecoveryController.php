<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Auth\AuthException;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Module\Auth\DatabaseRecoveryFactor;
use Sandadmin\Module\Auth\EmailResetDelivery;
use Sandadmin\Module\Auth\PasswordRecoveryService;
use Sandadmin\Module\Auth\WebhookSmsDelivery;
use Sandadmin\Module\Org\OrgException;
use support\Request;
use support\Response;
use Throwable;

/** 找回密码公开端点；账号是否存在、邮件或短信是否送达都从响应里抹平。 */
final class AuthRecoveryController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function capability(Request $request): Response
    {
        return $this->run($request, 'capability');
    }

    public function emailLink(Request $request): Response
    {
        return $this->run($request, 'email_link');
    }

    public function smsCode(Request $request): Response
    {
        return $this->run($request, 'sms_code');
    }

    public function verify(Request $request): Response
    {
        return $this->run($request, 'verify');
    }

    public function resetPassword(Request $request): Response
    {
        return $this->run($request, 'reset_password');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function runCapability(PasswordRecoveryService $service, string $requestId): array
    {
        return ApiOutcome::ok($service->capability(), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function runEmailLink(PasswordRecoveryService $service, Request $request, string $requestId): array
    {
        $body = $this->body($request);
        $account = is_string($body['account'] ?? null) ? $body['account'] : '';

        return ApiOutcome::ok($service->requestEmailLink($account), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function runSmsCode(PasswordRecoveryService $service, Request $request, string $requestId): array
    {
        $body = $this->body($request);
        $account = is_string($body['account'] ?? null) ? $body['account'] : '';

        return ApiOutcome::ok($service->requestSmsCode($account), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function runVerify(PasswordRecoveryService $service, Request $request, string $requestId): array
    {
        $body = $this->body($request);
        $token = is_string($body['token'] ?? null) ? $body['token'] : '';
        if ($token !== '') {
            return ApiOutcome::ok($service->verifyToken($token), $requestId);
        }
        $account = is_string($body['account'] ?? null) ? $body['account'] : '';
        $code = is_string($body['code'] ?? null) ? $body['code'] : '';

        return ApiOutcome::ok($service->verifySmsCode($account, $code), $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function runReset(PasswordRecoveryService $service, Request $request, string $requestId): array
    {
        $body = $this->body($request);
        $token = is_string($body['token'] ?? null) ? $body['token'] : '';
        $newPassword = is_string($body['new_password'] ?? null) ? $body['new_password'] : '';
        $proof = is_array($body['second_factor'] ?? null) ? $this->stringKeys($body['second_factor']) : [];

        return ApiOutcome::ok(
            $service->resetPassword($token, $newPassword, $proof, $requestId, ClientIpResolver::clientIp($request), $this->device($request)),
            $requestId,
        );
    }

    private function run(Request $request, string $action): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            // 找回密码走系统表；公开路由没有组织上下文，不能经组织连接工厂取库。
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }
            $connection = $database->dbal();
            $service = new PasswordRecoveryService(
                $connection,
                [
                    EmailResetDelivery::fromConfig(),
                    WebhookSmsDelivery::fromConfig(),
                ],
                new DatabaseRecoveryFactor($connection, $this->crypto()),
            );

            $outcome = match ($action) {
                'capability' => $this->runCapability($service, $requestId),
                'email_link' => $this->runEmailLink($service, $request, $requestId),
                'sms_code' => $this->runSmsCode($service, $request, $requestId),
                'verify' => $this->runVerify($service, $request, $requestId),
                'reset_password' => $this->runReset($service, $request, $requestId),
                default => throw new \LogicException(ErrorText::detail('recovery_action_unknown')),
            };

            return $this->send($outcome);
        } catch (AuthException $error) {
            if ($error->errorCode === ErrorCodeRegistry::RECOVERY_UNAVAILABLE) {
                return $this->send($this->deny($error->getMessage(), $requestId));
            }

            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('AuthRecoveryController 异常 ' . $error::class);

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function deny(string $message, string $requestId): array
    {
        return ApiOutcome::fail(403, ErrorCodeRegistry::RECOVERY_UNAVAILABLE, $message, [], $requestId);
    }

    private function crypto(): ?Crypto
    {
        try {
            return new Crypto(EnvKeyProvider::fromEnv());
        } catch (Throwable) {
            return null;
        }
    }

    private function device(Request $request): ?string
    {
        $agent = $request->header('user-agent');

        return is_string($agent) ? mb_substr($agent, 0, 64) : null;
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        return RequestBody::parse($request);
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
