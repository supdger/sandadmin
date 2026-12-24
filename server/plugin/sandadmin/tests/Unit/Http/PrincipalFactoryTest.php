<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\PrincipalFactory;
use support\Request;
use Webman\Context;

/** 传入强一致连接时，会话校验、用户状态与权限码读取必须全部命中主库连接，业务路由连接不用于授权判定。 */
final class PrincipalFactoryTest extends TestCase
{
    private const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        Context::reset();
    }

    protected function tearDown(): void
    {
        // 进程静态上下文不带出本测试，避免后续用例读到这里的已认证用户。
        Context::reset();
    }

    public function testAuthReadsHitStrongConnectionOnly(): void
    {
        $strong = new PrincipalProbeConnection();
        $business = new PrincipalProbeConnection();
        $provider = PrincipalFactory::create($business, $strong);

        $actor = $provider->resolve(new Request(
            "GET /api/admin/v1/users HTTP/1.1\r\n"
            . "Host: example.test\r\n"
            . 'Cookie: sandadmin_session=' . self::TOKEN . "\r\n\r\n",
        ));

        self::assertNotNull($actor);
        self::assertSame(5, $actor->userId);
        self::assertSame(
            [],
            $business->reads,
            '业务路由连接不得承担会话与授权读取：' . implode(' | ', array_column($business->reads, 0)),
        );
        $kinds = array_column($strong->reads, 0);
        self::assertContains('session_exists', $kinds);
        self::assertContains('session_user', $kinds);
        self::assertContains('user_state', $kinds);
        self::assertContains('permissions', $kinds);
        self::assertContains('heartbeat', $kinds);
    }

    public function testFallbackKeepsBusinessConnectionWhenNoStrongGiven(): void
    {
        $business = new PrincipalProbeConnection();
        $provider = PrincipalFactory::create($business);

        $actor = $provider->resolve(new Request(
            "GET /api/admin/v1/users HTTP/1.1\r\n"
            . "Host: example.test\r\n"
            . 'Cookie: sandadmin_session=' . self::TOKEN . "\r\n\r\n",
        ));

        self::assertNotNull($actor);
        self::assertNotEmpty($business->reads, '未传强一致连接时退回业务连接自身');
    }
}

/** 授权读取探针：按 SQL 形状编排会话与用户结果，逐条记录读取发生在哪条连接上。 */
final class PrincipalProbeConnection extends Connection
{
    /** @var list<array{string, string}> */
    public array $reads = [];

    public function __construct(
        array $params = ['driver' => 'pdo_mysql', 'serverVersion' => '8.4.0'],
        ?\Doctrine\DBAL\Driver $driver = null,
        ?\Doctrine\DBAL\Configuration $config = null,
    ) {
        parent::__construct($params, $driver ?? new \Doctrine\DBAL\Driver\PDO\MySQL\Driver(), $config);
    }

    /** @param array<array-key, mixed> $params */
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        $this->reads[] = ['session_exists', $query];

        return 1;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function fetchAssociative(string $query, array $params = [], array $types = []): array
    {
        if (str_contains($query, 'sand_system_session s')) {
            $this->reads[] = ['session_user', $query];

            return ['session_id' => 10, 'user_id' => 5, 'authz_version' => 3];
        }
        $this->reads[] = ['user_state', $query];

        return [
            'id' => 5,
            'nickname' => '管理员',
            'dept_id' => 1,
            'is_super' => false,
            'must_change_password' => false,
        ];
    }

    /** @param array<array-key, mixed> $params */
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        $this->reads[] = ['heartbeat', $sql];

        return 1;
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return list<mixed>
     */
    public function fetchFirstColumn(string $query, array $params = [], array $types = []): array
    {
        $this->reads[] = ['permissions', $query];

        return ['system:user:list'];
    }
}
