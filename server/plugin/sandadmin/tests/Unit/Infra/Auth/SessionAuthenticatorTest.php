<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Infra\Auth\SessionAuthenticator;

/** 会话认证强一致与心跳行数：主库已吊销或心跳 0 行都必须立即拒绝。 */
final class SessionAuthenticatorTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    public function testValidSessionAuthenticates(): void
    {
        $connection = new AuthConnectionProbe();
        $user = (new SessionAuthenticator($connection))->authenticate(self::TOKEN);

        self::assertSame('5', $user->id);
        self::assertSame(3, $user->authzVersion);
        self::assertNotEmpty(array_filter(
            $connection->writes,
            static fn (string $sql): bool => str_contains($sql, 'UPDATE sand_system_session'),
        ));
    }

    public function testZeroRowHeartbeatRejectedWhenRevoked(): void
    {
        $connection = new AuthConnectionProbe();
        $connection->affectedRows = 0;
        $connection->confirmResult = false;

        $this->expectException(SessionExpiredException::class);
        (new SessionAuthenticator($connection))->authenticate(self::TOKEN);
    }

    public function testZeroRowHeartbeatAcceptedWhenSessionAlive(): void
    {
        $connection = new AuthConnectionProbe();
        $connection->affectedRows = 0;
        $connection->confirmResult = 1;

        $user = (new SessionAuthenticator($connection))->authenticate(self::TOKEN);

        self::assertSame('5', $user->id);
    }

    public function testRevokedSessionRejected(): void
    {
        $connection = new AuthConnectionProbe();
        $connection->rowResult = false;

        $this->expectException(SessionExpiredException::class);
        (new SessionAuthenticator($connection))->authenticate(self::TOKEN);
    }

    public function testUnknownTokenRejected(): void
    {
        $connection = new AuthConnectionProbe();
        $connection->existsResult = false;

        $this->expectException(UnauthenticatedException::class);
        (new SessionAuthenticator($connection))->authenticate(self::TOKEN);
    }

    public function testRoutedConnectionForcedToPrimary(): void
    {
        $connection = new RoutedAuthProbe();
        (new SessionAuthenticator($connection))->authenticate(self::TOKEN);

        self::assertGreaterThanOrEqual(1, $connection->primaryForces, '认证链必须先把路由连接钉到主库');
    }

    public function testRoutedConnectionZeroRowHeartbeatRejected(): void
    {
        $connection = new RoutedAuthProbe();
        $connection->affectedRows = 0;
        $connection->confirmResult = false;

        $this->expectException(SessionExpiredException::class);
        (new SessionAuthenticator($connection))->authenticate(self::TOKEN);
    }
}

/** 可控 DBAL 连接替身：serverVersion 入参让方言解析不触网，查询结果由测试直接编排。 */
class AuthConnectionProbe extends Connection
{
    public mixed $existsResult = 1;

    /** @var array<string, mixed>|false */
    public array|false $rowResult = ['session_id' => 10, 'user_id' => 5, 'authz_version' => 3];

    public int $affectedRows = 1;

    /** @var list<string> */
    public array $writes = [];

    public function __construct(
        array $params = ['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'],
        ?\Doctrine\DBAL\Driver $driver = null,
        ?\Doctrine\DBAL\Configuration $config = null,
    ) {
        parent::__construct($params, $driver ?? new \Doctrine\DBAL\Driver\PDO\MySQL\Driver(), $config);
    }

    /** 主库仲裁查询结果：0 行心跳后复查会话是否仍存活。 */
    public mixed $confirmResult = 1;

    /** @param array<array-key, mixed> $params */
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'WHERE id = :id')) {
            return $this->confirmResult;
        }

        return $this->existsResult;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<string, mixed>|false
     */
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return $this->rowResult;
    }

    /** @param array<array-key, mixed> $params */
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->writes[] = $sql;

        return $this->affectedRows;
    }
}

/** 主从路由连接替身：只记录强一致钉库次数，不发生任何真实连接。 */
final class RoutedAuthProbe extends PrimaryReadReplicaConnection
{
    public int $primaryForces = 0;

    public mixed $existsResult = 1;

    /** @var array<string, mixed>|false */
    public array|false $rowResult = ['session_id' => 10, 'user_id' => 5, 'authz_version' => 3];

    public int $affectedRows = 1;

    public function __construct(
        array $params = [
            'driver' => 'pdo_mysql',
            'serverVersion' => '8.4.0',
            'primary' => ['host' => '127.0.0.1'],
            'replica' => [['host' => '127.0.0.1']],
        ],
        ?\Doctrine\DBAL\Driver $driver = null,
        ?\Doctrine\DBAL\Configuration $config = null,
    ) {
        parent::__construct($params, $driver ?? new \Doctrine\DBAL\Driver\PDO\MySQL\Driver(), $config);
    }

    public function ensureConnectedToPrimary(): void
    {
        $this->primaryForces++;
    }

    public mixed $confirmResult = 1;

    /** @param array<array-key, mixed> $params */
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'WHERE id = :id')) {
            return $this->confirmResult;
        }

        return $this->existsResult;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<string, mixed>|false
     */
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return $this->rowResult;
    }

    /** @param array<array-key, mixed> $params */
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        return $this->affectedRows;
    }
}
