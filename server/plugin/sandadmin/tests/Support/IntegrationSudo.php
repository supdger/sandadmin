<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Module\Lifecycle\DatabaseSudoStore;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Lifecycle\SudoVerifier;

/** 集成测试 sudo 助手：存储走真实数据库，凭据核验只固定接受测试口令。 */
final class IntegrationSudo
{
    public const SESSION_ID = '1';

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


    /** 登记一条真实数据库会话；执行器复核必须使用持久会话，不能用用户标识伪造。 */
    public static function ensureSession(Connection $connection, int $userId): void
    {
        $connection->executeStatement(
            'INSERT INTO sand_system_session (id, user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (:id, :user_id, :token_hash, :auth_method, :ip, :expire_time)',
            [
                'id' => 1,
                'user_id' => $userId,
                'token_hash' => hash('sha256', 'integration-sudo-token'),
                'auth_method' => 'password',
                'ip' => '127.0.0.1',
                'expire_time' => gmdate('Y-m-d H:i:s', time() + 86400),
            ],
        );
    }

    public static function token(SudoService $service, SudoScope $scope): string
    {
        // 发号租约窗口刚领取时可落在前次 10 秒安全水位内；这是发号器明示的可重试态。
        $deadline = microtime(true) + 12.0;
        while (true) {
            try {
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
            } catch (SnowflakeUnavailableException $error) {
                if ($error->reason !== SnowflakeUnavailableReason::WaitingClock || microtime(true) >= $deadline) {
                    throw $error;
                }
                usleep(50_000);
            }
        }
    }
}
