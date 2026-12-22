<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Lifecycle\DatabaseSudoStore;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Lifecycle\SudoVerifier;

/** 集成测试 sudo 助手：存储走真实数据库，凭据核验只固定接受测试口令。 */
final class IntegrationSudo
{
    public const SESSION_ID = 'integration-sudo-session';

    public const AUTHZ_VERSION = 1;

    public static function service(Connection $connection): SudoService
    {
        $verifier = new class implements SudoVerifier {
            public function verify(int $userId, int $authzVersion, string $method, string $credential, \DateTimeImmutable $now): bool
            {
                return $method === 'password' && $credential === 'ok-pass';
            }

            public function availableMethods(int $userId): array
            {
                return ['password'];
            }
        };

        return new SudoService(new DatabaseSudoStore($connection), $verifier);
    }

    public static function token(SudoService $service, SudoScope $scope): string
    {
        $challenge = $service->createChallenge($scope);
        $approval = $service->verifyChallenge(
            $challenge['challenge_id'],
            'password',
            'ok-pass',
            $scope->userId,
            $scope->sessionId,
            $scope->authzVersion,
        );

        return $approval['sudo_token'];
    }
}
