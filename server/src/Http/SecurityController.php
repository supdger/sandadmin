<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Security\ClientIpResolver;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Application\Security\SudoService;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Domain\Exception\DomainException;
use Sandadmin\Domain\Exception\InvalidRequestException;
use Sandadmin\Domain\Exception\PermissionDeniedException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Domain\Security\MfaException;
use Sandadmin\Domain\Security\SecurityAuditEvent;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\SudoThrottledException;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Security\DbalMfaStore;
use Sandadmin\Infra\Security\DbalSudoStore;
use Sandadmin\Infra\Security\SystemSecurityClock;
use support\Request;
use support\Response;

/**
 * 平台后台账号的双因素与 sudo 再验证入口；不接 SandIAM 产品用户身份。
 *
 * @phpstan-type Outcome array{status: int, body: array<string, mixed>}
 */
final class SecurityController
{
    private readonly MfaService $mfa;

    private readonly SudoService $sudo;

    private readonly RequestContextStore $contexts;

    public function __construct(
        ?MfaService $mfa = null,
        ?SudoService $sudo = null,
        ?RequestContextStore $contexts = null,
    ) {
        if ($mfa === null || $sudo === null) {
            $database = ProcessDatabase::fromWebman();
            if ($database === null) {
                throw new \RuntimeException(ErrorText::detail('security_database_missing'));
            }
            $clock = new SystemSecurityClock();
            $mfaStore = new DbalMfaStore($database);
            $crypto = new Crypto(EnvKeyProvider::fromEnv());
            $mfa ??= new MfaService($mfaStore, $crypto, $clock);
            $sudo ??= new SudoService(new DbalSudoStore($database), $mfa, $clock);
        }
        $this->mfa = $mfa;
        $this->sudo = $sudo;
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function mfaStatus(Request $request): Response
    {
        return $this->run($request, SecurityOperation::MfaStatus);
    }

    public function startMfaEnrollment(Request $request): Response
    {
        return $this->run($request, SecurityOperation::StartMfaEnrollment);
    }

    public function confirmMfaEnrollment(Request $request): Response
    {
        return $this->run($request, SecurityOperation::ConfirmMfaEnrollment);
    }

    public function replaceRecoveryCodes(Request $request): Response
    {
        return $this->run($request, SecurityOperation::ReplaceRecoveryCodes);
    }

    public function destroyMfa(Request $request): Response
    {
        return $this->run($request, SecurityOperation::DestroyMfa);
    }

    /** 代人重置只重置目标账号；路由契约另带管理权限与 sudo 要求。 */
    public function resetUserMfa(Request $request, string $user_id): Response
    {
        return $this->run($request, SecurityOperation::ResetUserMfa, $user_id);
    }

    public function verifySudo(Request $request): Response
    {
        return $this->run($request, SecurityOperation::VerifySudo);
    }

    /** @return Outcome */
    private function buildMfaStatusOutcome(string $requestId): array
    {
        return ApiOutcome::ok($this->mfa->status($this->loadSecurityUser()), $requestId);
    }

    /** @return Outcome */
    private function buildEnrollmentOutcome(string $requestId): array
    {
        $user = $this->loadSecurityUser();
        if ($this->mfa->hasActiveCredential($user->id) && $this->rebindActive($user->id)) {
            $sessionId = $this->contexts->get()?->user?->sessionId;
            if ($sessionId === null) {
                throw UnauthenticatedException::unauthenticated();
            }

            return ApiOutcome::ok($this->mfa->startRebindEnrollment($user, $sessionId), $requestId);
        }

        return ApiOutcome::ok($this->mfa->startEnrollment($user), $requestId);
    }

    /** @return Outcome */
    private function buildConfirmOutcome(Request $request, string $requestId): array
    {
        $user = $this->loadSecurityUser();
        if ($this->mfa->hasActiveCredential($user->id) && !$this->rebindActive($user->id)) {
            // 重绑确认不能只信候选密钥自己的截止：发起后 short sudo 窗可能先过期
            // 或被吊销，确认时必须按当前会话重新核一次。
            throw MfaException::invalidCode();
        }

        return ApiOutcome::ok($this->mfa->confirmEnrollment(
            $user->id,
            $this->readRequiredString($request, 'code'),
            $this->auditEvent($user, 'mfa-enroll', ErrorText::detail('audit_mfa_enrolled'), $user, $requestId, $request),
            $this->contexts->get()?->user?->sessionId,
        ), $requestId);
    }

    /** @return Outcome */
    private function buildRecoveryOutcome(Request $request, string $requestId): array
    {
        $user = $this->loadSecurityUser();

        return ApiOutcome::ok($this->mfa->regenerateRecoveryCodes(
            $user->id,
            $this->auditEvent($user, 'mfa-recovery-rotate', ErrorText::detail('audit_mfa_recovery_rotated'), $user, $requestId, $request),
        ), $requestId);
    }

    /** @return Outcome */
    private function buildDestroyOutcome(Request $request, string $requestId): array
    {
        $user = $this->loadSecurityUser();
        $this->mfa->disable(
            $user,
            $this->auditEvent($user, 'mfa-disable', ErrorText::detail('audit_mfa_disabled'), $user, $requestId, $request),
        );

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /** @return Outcome */
    private function buildResetOutcome(Request $request, string $targetUserId, string $requestId): array
    {
        $operator = $this->loadSecurityUser();
        $this->requirePermission($operator->id, PermissionRegistry::USER_RESET_MFA);
        if (!ctype_digit($targetUserId) || (int) $targetUserId <= 0) {
            throw new InvalidRequestException(ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['user_id' => ErrorText::detail('user_id_invalid')]);
        }
        $target = $this->mfa->findUser((int) $targetUserId);
        if ($target === null) {
            throw MfaException::targetNotFound();
        }
        if (!$this->mfa->canResetMfa($operator->id, $target->id)) {
            throw new PermissionDeniedException();
        }
        $this->mfa->resetMfa(
            (int) $targetUserId,
            $this->auditEvent($operator, 'mfa-reset', ErrorText::detail('audit_mfa_reset', ['account' => $target->accountName]), $target, $requestId, $request),
        );

        return ApiOutcome::ok(new \stdClass(), $requestId);
    }

    /** @return Outcome */
    private function buildSudoOutcome(Request $request, string $requestId): array
    {
        $user = $this->contexts->get()?->user;
        if ($user === null || !ctype_digit($user->id) || $user->sessionId === null) {
            throw UnauthenticatedException::unauthenticated();
        }
        $body = $this->readBody($request);
        $secondFactor = $body['code'] ?? $body['second_factor_code'] ?? null;
        $verification = $this->sudo->verify(
            (int) $user->id,
            $user->sessionId,
            $this->readRequiredString($request, 'password', false),
            is_string($secondFactor) ? $secondFactor : null,
        );

        return ApiOutcome::ok([
            'sudo_until_time' => $verification['until']->format(DATE_ATOM),
            'sudo_scope' => $verification['scope'],
        ], $requestId);
    }

    private function rebindActive(int $userId): bool
    {
        $user = $this->contexts->get()?->user;

        return $user !== null
            && ctype_digit($user->id)
            && (int) $user->id === $userId
            && $user->sessionId !== null
            && $this->sudo->isRebindActive($userId, $user->sessionId);
    }

    private function auditEvent(
        SecurityUser $actor,
        string $action,
        string $actionText,
        SecurityUser $target,
        string $requestId,
        ?Request $request,
    ): SecurityAuditEvent {
        $agent = $request?->header('user-agent');

        return new SecurityAuditEvent(
            $actor->id,
            $actor->accountName,
            $action,
            $actionText,
            $target->id,
            $target->accountName,
            $requestId,
            $request === null ? null : ClientIpResolver::clientIp($request),
            is_string($agent) ? mb_substr($agent, 0, 64) : null,
        );
    }

    private function requirePermission(int $userId, string $permission): void
    {
        if (!$this->mfa->userCan($userId, $permission)) {
            throw new PermissionDeniedException();
        }
    }

    private function loadSecurityUser(): SecurityUser
    {
        $user = $this->contexts->get()?->user;
        if ($user === null || !ctype_digit($user->id)) {
            throw UnauthenticatedException::unauthenticated();
        }
        $securityUser = $this->mfa->findUser((int) $user->id);
        if ($securityUser === null) {
            throw new UnauthenticatedException(ErrorText::detail('account_state_changed'));
        }

        return $securityUser;
    }

    private function readRequiredString(Request $request, string $name, bool $trim = true): string
    {
        $value = $this->readBody($request)[$name] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidRequestException(ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [$name => ErrorText::detail('field_required_named', ['name' => $name])]);
        }

        return $trim ? trim($value) : $value;
    }

    private function run(Request $request, SecurityOperation $operation, string $targetUserId = ''): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        $retryAfter = null;
        try {
            $outcome = match ($operation) {
                SecurityOperation::MfaStatus => $this->buildMfaStatusOutcome($requestId),
                SecurityOperation::StartMfaEnrollment => $this->buildEnrollmentOutcome($requestId),
                SecurityOperation::ConfirmMfaEnrollment => $this->buildConfirmOutcome($request, $requestId),
                SecurityOperation::ReplaceRecoveryCodes => $this->buildRecoveryOutcome($request, $requestId),
                SecurityOperation::DestroyMfa => $this->buildDestroyOutcome($request, $requestId),
                SecurityOperation::ResetUserMfa => $this->buildResetOutcome($request, $targetUserId, $requestId),
                SecurityOperation::VerifySudo => $this->buildSudoOutcome($request, $requestId),
            };
        } catch (DomainException $error) {
            $outcome = ApiOutcome::fail($error->httpStatus(), $error->errorCode(), $error->getMessage(), self::mapFieldMessages($error->fields()), $requestId);
            if ($error instanceof SudoThrottledException) {
                $retryAfter = $error->retryAfterSeconds;
            }
        } catch (\Throwable $error) {
            error_log('SecurityController 异常 ' . $error::class . ' request_id=' . $requestId);
            $outcome = ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }

        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => $requestId];
        if ($retryAfter !== null) {
            $headers['Retry-After'] = (string) max(1, $retryAfter);
        }

        return new Response(
            $outcome['status'],
            $headers,
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * DomainException 内字段错误是单条文案；契约信封要求文案列表。
     *
     * @param array<string, string> $fields
     * @return array<string, list<string>>
     */
    private static function mapFieldMessages(array $fields): array
    {
        $messages = [];
        foreach ($fields as $field => $message) {
            $messages[$field] = [$message];
        }

        return $messages;
    }

    /** @return array<string, mixed> */
    private function readBody(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted) && $posted !== []) {
            return $this->keepStringKeys($posted);
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->keepStringKeys($decoded) : [];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function keepStringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
