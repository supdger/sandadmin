<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * 操作级二次验证服务（sudo challenge / verify / consume）。
 * 凭据严格绑定 user_id、session_id、authz_version、operation、plugin_code、
 * target_version、package_sha256、request_hash、expires_at、consumed_at，
 * 默认有效期 300 秒、单次消费。
 */
final class SudoService
{
    public const DEFAULT_TTL_SECONDS = 300;

    private const MAX_VERIFY_FAILURES = 5;

    private const FAILURE_WINDOW_SECONDS = 300;

    public const HEADER_NAME = 'X-Sudo-Token';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param callable(): \DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly SudoStore $store,
        private readonly SudoVerifier $verifier,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null
            ? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
            : \Closure::fromCallable($clock);
    }

    /**
     * 发起二次验证挑战，返回 SudoChallengeResponse 契约形状。
     *
     * @return array{challenge_id: string, methods: list<'password'|'totp'>, expires_at: string}
     */
    public function createChallenge(SudoScope $scope): array
    {
        $now = ($this->clock)();
        $expiresAt = $now->modify('+' . $this->ttlSeconds . ' seconds');
        $challengeId = 'sch_' . bin2hex(random_bytes(16));
        $methods = $this->verifier->availableMethods($scope->userId);
        if ($methods === []) {
            $methods = ['password'];
        }
        $this->store->saveChallenge($challengeId, [
            'challenge_id' => $challengeId,
            'user_id' => $scope->userId,
            'session_id' => $scope->sessionId,
            'authz_version' => $scope->authzVersion,
            'operation' => $scope->operation->value,
            'plugin_code' => $scope->pluginCode,
            'target_version' => $scope->targetVersion,
            'package_sha256' => $scope->packageHash,
            'request_hash' => $scope->requestHash,
            'methods' => $methods,
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'consumed_at' => null,
        ], $expiresAt);

        return [
            'challenge_id' => $challengeId,
            'methods' => $methods,
            'expires_at' => $expiresAt->format(DATE_ATOM),
        ];
    }

    /**
     * 校验挑战并签发一次性 SudoApprovalToken。
     *
     * @param 'password'|'totp' $method
     *
     * @return array{
     *     approval_id: string,
     *     sudo_token: string,
     *     user_id: string,
     *     session_id: string,
     *     authz_version: int,
     *     operation: string,
     *     plugin_code: string,
     *     target_version: ?string,
     *     package_sha256: ?string,
     *     request_hash: string,
     *     expires_at: string,
     *     consumed_at: null
     * }
     */
    public function verifyChallenge(
        string $challengeId,
        string $method,
        string $credential,
        int $userId,
        string $sessionId,
        int $authzVersion,
        string $source = '',
    ): array {
        $now = ($this->clock)();
        $record = $this->store->findChallenge($challengeId);
        if ($record === null) {
            throw SudoException::invalid();
        }
        if (($record['consumed_at'] ?? null) !== null) {
            throw SudoException::consumed();
        }
        if (self::isExpired($record['expires_at'] ?? null, $now)) {
            throw SudoException::invalid();
        }
        if (!self::matchesSubject($record, $userId, $sessionId, $authzVersion)) {
            throw SudoException::invalid();
        }
        $failureScope = 'u:' . $userId . '|s:' . $sessionId . '|src:' . trim($source);
        try {
            if (!$this->store->recordFailure($failureScope, self::MAX_VERIFY_FAILURES, self::FAILURE_WINDOW_SECONDS, $now)) {
                throw SudoException::rateLimited();
            }
        } catch (SudoException $error) {
            throw $error;
        } catch (\Throwable) {
            // 鉴权计数存储不可用时 fail-closed，绝不放行验证。
            throw SudoException::invalid();
        }
        try {
            $verified = $this->verifier->verify($userId, $authzVersion, $method, $credential, $now);
        } catch (\Throwable) {
            $verified = false;
        }
        if (!$verified) {
            throw SudoException::credentialInvalid();
        }
        try {
            $this->store->resetFailures($failureScope);
        } catch (\Throwable) {
            throw SudoException::invalid();
        }
        if (!$this->store->consumeChallenge($challengeId, $now)) {
            $latest = $this->store->findChallenge($challengeId);
            if (is_array($latest) && ($latest['consumed_at'] ?? null) !== null) {
                throw SudoException::consumed();
            }
            throw SudoException::invalid();
        }

        $approvalId = (string) SnowflakeRuntime::next();
        $sudoToken = 'sudo_' . bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $sudoToken);
        $expiresAt = $now->modify('+' . $this->ttlSeconds . ' seconds');
        $operation = is_string($record['operation'] ?? null) ? $record['operation'] : '';
        $pluginCode = is_string($record['plugin_code'] ?? null) ? $record['plugin_code'] : '';
        $targetVersion = is_string($record['target_version'] ?? null) ? $record['target_version'] : null;
        $packageHash = is_string($record['package_sha256'] ?? null) ? $record['package_sha256'] : null;
        $requestHash = is_string($record['request_hash'] ?? null) ? $record['request_hash'] : '';

        $approvalRecord = [
            'approval_id' => $approvalId,
            'user_id' => $userId,
            'session_id' => $sessionId,
            'authz_version' => $authzVersion,
            'operation' => $operation,
            'plugin_code' => $pluginCode,
            'target_version' => $targetVersion,
            'package_sha256' => $packageHash,
            'request_hash' => $requestHash,
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'consumed_at' => null,
        ];
        $this->store->saveApproval($tokenHash, $approvalRecord, $expiresAt);

        return [
            'approval_id' => $approvalId,
            'sudo_token' => $sudoToken,
            'user_id' => (string) $userId,
            'session_id' => $sessionId,
            'authz_version' => $authzVersion,
            'operation' => $operation,
            'plugin_code' => $pluginCode,
            'target_version' => $targetVersion,
            'package_sha256' => $packageHash,
            'request_hash' => $requestHash,
            'expires_at' => $expiresAt->format(DATE_ATOM),
            'consumed_at' => null,
        ];
    }

    /**
     * 核验并一次性消费 X-Sudo-Token，返回 approval_id。
     */
    public function consumeApproval(?string $sudoToken, SudoScope $expected): string
    {
        if ($sudoToken === null || trim($sudoToken) === '') {
            throw SudoException::required();
        }
        $now = ($this->clock)();
        $tokenHash = hash('sha256', trim($sudoToken));
        $record = $this->store->findApproval($tokenHash);
        if ($record === null) {
            throw SudoException::invalid();
        }
        if (($record['consumed_at'] ?? null) !== null) {
            throw SudoException::consumed();
        }
        if (self::isExpired($record['expires_at'] ?? null, $now)) {
            throw SudoException::invalid();
        }
        $boundScope = self::scopeFromRecord($record);
        if ($boundScope === null || !$boundScope->matches($expected)) {
            throw SudoException::invalid();
        }
        if (!$this->store->consumeApproval($tokenHash, $now)) {
            $latest = $this->store->findApproval($tokenHash);
            if (is_array($latest) && ($latest['consumed_at'] ?? null) !== null) {
                throw SudoException::consumed();
            }
            throw SudoException::invalid();
        }

        $approvalId = $record['approval_id'] ?? null;

        return is_string($approvalId) ? $approvalId : '';
    }

    /** @param array<string, mixed> $record */
    private static function matchesSubject(array $record, int $userId, string $sessionId, int $authzVersion): bool
    {
        $storedUser = $record['user_id'] ?? null;
        $storedSession = $record['session_id'] ?? null;
        $storedVersion = $record['authz_version'] ?? null;

        return is_int($storedUser) && $storedUser === $userId
            && is_string($storedSession) && hash_equals($storedSession, $sessionId)
            && is_int($storedVersion) && $storedVersion === $authzVersion;
    }

    /** @param array<string, mixed> $record */
    private static function scopeFromRecord(array $record): ?SudoScope
    {
        $userId = $record['user_id'] ?? null;
        $sessionId = $record['session_id'] ?? null;
        $authzVersion = $record['authz_version'] ?? null;
        $rawOp = $record['operation'] ?? null;
        $pluginCode = $record['plugin_code'] ?? null;
        $targetVersion = $record['target_version'] ?? null;
        $packageHash = $record['package_sha256'] ?? null;
        $requestHash = $record['request_hash'] ?? null;
        if (!is_int($userId) || !is_string($sessionId) || !is_int($authzVersion)
            || !is_string($rawOp) || !is_string($pluginCode) || !is_string($requestHash)) {
            return null;
        }
        $operation = SudoOperation::tryFrom($rawOp);
        if ($operation === null) {
            return null;
        }

        return new SudoScope(
            userId: $userId,
            sessionId: $sessionId,
            authzVersion: $authzVersion,
            operation: $operation,
            pluginCode: $pluginCode,
            targetVersion: is_string($targetVersion) ? $targetVersion : null,
            packageHash: is_string($packageHash) ? $packageHash : null,
            requestHash: $requestHash,
        );
    }

    private static function isExpired(mixed $rawExpires, \DateTimeImmutable $now): bool
    {
        if (!is_string($rawExpires) || $rawExpires === '') {
            return true;
        }
        try {
            return new \DateTimeImmutable($rawExpires) <= $now;
        } catch (\Throwable) {
            return true;
        }
    }
}
