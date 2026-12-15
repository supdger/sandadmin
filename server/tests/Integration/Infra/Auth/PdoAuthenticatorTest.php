<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Auth;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Auth\PdoAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Tests\Integration\Support\PgFileCase;

/** 生产会话认证链真实库验收。需要 SAND_TEST_DB_URL。 */
#[Group('integration')]
final class PdoAuthenticatorTest extends PgFileCase
{
    public function testValidExpiredRevokedAndForgedTokensAreDistinguished(): void
    {
        $auth = new PdoAuthenticator(self::pdo());
        $validToken = bin2hex(random_bytes(32));
        $expiredToken = bin2hex(random_bytes(32));
        $revokedToken = bin2hex(random_bytes(32));
        $hashes = array_map(static fn (string $token): string => hash('sha256', $token), [$validToken, $expiredToken, $revokedToken]);
        try {
            $this->insertSession($validToken, 1, null);
            $this->insertSession($expiredToken, -1, null);
            $this->insertSession($revokedToken, 1, 'logout');

            $user = $auth->authenticate($validToken);
            self::assertSame((string) self::$userId, $user->id);
            self::assertGreaterThanOrEqual(1, $user->authzVersion);

            $expiredRejected = false;
            try {
                $auth->authenticate($expiredToken);
            } catch (SessionExpiredException) {
                $expiredRejected = true;
            }
            self::assertTrue($expiredRejected);

            $revokedRejected = false;
            try {
                $auth->authenticate($revokedToken);
            } catch (SessionExpiredException) {
                $revokedRejected = true;
            }
            self::assertTrue($revokedRejected);

            $forgedRejected = false;
            try {
                $auth->authenticate(bin2hex(random_bytes(32)));
            } catch (UnauthenticatedException) {
                $forgedRejected = true;
            }
            self::assertTrue($forgedRejected);
        } finally {
            $statement = self::pdo()->prepare('DELETE FROM sand_system_session WHERE token_hash = ?');
            foreach ($hashes as $hash) {
                $statement->execute([$hash]);
            }
        }
    }

    private function insertSession(string $token, int $expireHours, ?string $revokedReason): void
    {
        $dialect = SqlDialect::fromPdo(self::pdo());
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $create = $now->modify('-2 hours');
        $expire = $now->modify(($expireHours >= 0 ? '+' : '') . $expireHours . ' hours');
        self::pdo()->prepare(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, create_time, expire_time, revoked_time, revoked_reason)'
            . ' VALUES (:user_id, :token_hash, \'password\', \'127.0.0.1\', :create_time, :expire_time, :revoked_time, :revoked_reason)'
        )->execute([
            'user_id' => self::$userId,
            'token_hash' => hash('sha256', $token),
            'create_time' => $dialect->formatTime($create),
            'expire_time' => $dialect->formatTime($expire),
            'revoked_time' => $revokedReason === null ? null : $dialect->formatTime($now),
            'revoked_reason' => $revokedReason,
        ]);
    }
}
