<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Lifecycle;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Module\Lifecycle\DatabaseSudoVerifier;
use Sandadmin\Module\Lifecycle\MemorySudoStore;
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Lifecycle\SudoVerifier;

/** 操作级二次验证（sudo）：挑战、口令/TOTP 校验、过期、重复消费、撤权与绑定篡改测试。 */
final class SudoServiceTest extends TestCase
{
    public function testHappyPathAndSingleConsumption(): void
    {
        $now = new \DateTimeImmutable('2026-12-21T03:00:00Z');
        $service = $this->makeService(static fn (): \DateTimeImmutable => $now);
        $scope = $this->scope();

        $challenge = $service->createChallenge($scope);
        self::assertSame(['password', 'totp'], $challenge['methods']);
        self::assertNotEmpty($challenge['challenge_id']);

        $approval = $service->verifyChallenge($challenge['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2);
        self::assertSame('7', $approval['user_id']);
        self::assertSame('plugin_install', $approval['operation']);
        self::assertArrayHasKey('consumed_at', $approval);

        // 首次消费成功
        $approvalId = $service->consumeApproval($approval['sudo_token'], $scope);
        self::assertSame($approval['approval_id'], $approvalId);

        // 重复消费返回 409 SUDO_CHALLENGE_CONSUMED
        try {
            $service->consumeApproval($approval['sudo_token'], $scope);
            self::fail('重复消费必须抛异常');
        } catch (SudoException $error) {
            self::assertSame(409, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_CONSUMED, $error->errorCode);
        }
    }

    public function testExpiredChallengeAndTokenRejected(): void
    {
        $now = new \DateTimeImmutable('2026-12-21T03:00:00Z');
        $service = $this->makeService(static function () use (&$now): \DateTimeImmutable {
            return $now;
        }, 300);
        $scope = $this->scope();

        $challenge = $service->createChallenge($scope);
        $now = $now->modify('+301 seconds');

        try {
            $service->verifyChallenge($challenge['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2);
            self::fail('过期挑战必须拒绝');
        } catch (SudoException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $error->errorCode);
        }

        // 签发 token 后超时同样拒绝
        $fresh = $service->createChallenge($scope);
        $approval = $service->verifyChallenge($fresh['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2);
        $now = $now->modify('+301 seconds');

        try {
            $service->consumeApproval($approval['sudo_token'], $scope);
            self::fail('过期凭据必须拒绝');
        } catch (SudoException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $error->errorCode);
        }
    }

    public function testRevokedAuthzOrTamperedScopeRejected(): void
    {
        $now = new \DateTimeImmutable('2026-12-21T03:00:00Z');
        $service = $this->makeService(static fn (): \DateTimeImmutable => $now);
        $scope = $this->scope();

        $challenge = $service->createChallenge($scope);
        $approval = $service->verifyChallenge($challenge['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2);

        // authz_version 变更（撤权）
        $revokedScope = new SudoScope(7, 'sess-a', 3, SudoOperation::PluginInstall, 'sand-ai', '1.0.0', null, $scope->requestHash);
        try {
            $service->consumeApproval($approval['sudo_token'], $revokedScope);
            self::fail('撤权后必须拒绝');
        } catch (SudoException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $error->errorCode);
        }

        // 请求体篡改（request_hash 不一致）
        $tamperedScope = new SudoScope(7, 'sess-a', 2, SudoOperation::PluginInstall, 'sand-ai', '1.0.0', null, hash('sha256', 'other'));
        try {
            $service->consumeApproval($approval['sudo_token'], $tamperedScope);
            self::fail('请求体篡改必须拒绝');
        } catch (SudoException $error) {
            self::assertSame(422, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $error->errorCode);
        }
    }

    public function testWrongCredentialReturns401AndMissingTokenReturns403(): void
    {
        $now = new \DateTimeImmutable('2026-12-21T03:00:00Z');
        $service = $this->makeService(static fn (): \DateTimeImmutable => $now);
        $scope = $this->scope();
        $challenge = $service->createChallenge($scope);

        try {
            $service->verifyChallenge($challenge['challenge_id'], 'password', 'wrong', 7, 'sess-a', 2);
            self::fail('错误凭据必须 401');
        } catch (SudoException $error) {
            self::assertSame(401, $error->status);
            self::assertSame(ErrorCodeRegistry::CREDENTIAL_INVALID, $error->errorCode);
        }

        try {
            $service->consumeApproval(null, $scope);
            self::fail('缺少 token 必须 403');
        } catch (SudoException $error) {
            self::assertSame(403, $error->status);
            self::assertSame(ErrorCodeRegistry::SUDO_REQUIRED, $error->errorCode);
        }
    }

    public function testVerifyFailuresAreRateLimitedPerAccountSessionAndSource(): void
    {
        $now = new \DateTimeImmutable('2026-12-21T03:00:00Z');
        $service = $this->makeService(static fn (): \DateTimeImmutable => $now);
        $scope = $this->scope();
        $challenge = $service->createChallenge($scope);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $service->verifyChallenge($challenge['challenge_id'], 'password', 'wrong', 7, 'sess-a', 2, '127.0.0.1');
                self::fail('错误凭据必须 401');
            } catch (SudoException $error) {
                self::assertSame(ErrorCodeRegistry::CREDENTIAL_INVALID, $error->errorCode);
            }
        }
        try {
            $service->verifyChallenge($challenge['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2, '127.0.0.1');
            self::fail('超过失败上限后正确凭据也不得放行');
        } catch (SudoException $error) {
            self::assertSame(429, $error->status);
            self::assertSame(ErrorCodeRegistry::RATE_LIMITED, $error->errorCode);
        }

        $fresh = $service->createChallenge($scope);
        $approval = $service->verifyChallenge($fresh['challenge_id'], 'password', 'secret-pass', 7, 'sess-a', 2, '10.0.0.8');
        self::assertNotEmpty($approval['sudo_token'], '来源维度独立计数，不能把别的来源一并锁死');
    }

    public function testTotpVerificationMatchesRfc6238(): void
    {
        // Base32("12345678901234567890") = GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $at = new \DateTimeImmutable('@59');
        $code = DatabaseSudoVerifier::totpCode('12345678901234567890', 1);

        self::assertSame('287082', $code);
        self::assertTrue(DatabaseSudoVerifier::verifyTotp($secret, '287082', $at));
        self::assertFalse(DatabaseSudoVerifier::verifyTotp($secret, '000000', $at));
    }

    public function testPayloadHashUsesBrowserCanonicalJsonShape(): void
    {
        self::assertSame(hash('sha256', '{}'), SudoScope::hashPayload([]));

        $canonical = '{"a":{"c":"x","d":true},"b":1}';
        self::assertSame(
            hash('sha256', $canonical),
            SudoScope::hashPayload(['b' => 1, 'a' => ['d' => true, 'c' => 'x']]),
        );
    }

    /** @param callable(): \DateTimeImmutable $clock */
    private function makeService(callable $clock, int $ttl = 300): SudoService
    {
        $verifier = new class implements SudoVerifier {
            public function verify(int $userId, int $authzVersion, string $method, string $credential, \DateTimeImmutable $now): bool
            {
                return $method === 'password' && $credential === 'secret-pass';
            }

            public function availableMethods(int $userId): array
            {
                return ['password', 'totp'];
            }
        };

        return new SudoService(new MemorySudoStore(), $verifier, $ttl, $clock);
    }

    private function scope(): SudoScope
    {
        return new SudoScope(
            userId: 7,
            sessionId: 'sess-a',
            authzVersion: 2,
            operation: SudoOperation::PluginInstall,
            pluginCode: 'sand-ai',
            targetVersion: '1.0.0',
            packageHash: null,
            requestHash: SudoScope::hashPayload(['plugin_code' => 'sand-ai', 'target_version' => '1.0.0']),
        );
    }
}
