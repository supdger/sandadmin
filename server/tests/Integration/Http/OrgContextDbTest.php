<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext as AuthRequestContext;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;
use Sandadmin\Http\Middleware\OrgContextMiddleware;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

/** 跨组织授权拒绝必须由真实数据库成员关系读验，不用内存映射替身。 */
final class OrgContextDbTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->createTenantTables();
        $this->seedTenants();
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->executeStatement('DROP TABLE IF EXISTS sand_test_tenant_member');
            $this->conn->executeStatement('DROP TABLE IF EXISTS sand_test_tenant_org');
            $this->conn->close();
        }
    }

    public function testMembershipIsReadAgainFromRealDatabaseOnEveryResolution(): void
    {
        $seen = [];
        $first = $this->dispatchFor('user-seven', 7, static function () use (&$seen): Response {
            $seen[] = (new OrgContextStore())->requireCurrent()->org()->orgId();

            return new Response(204);
        });
        self::assertSame(204, $first->getStatusCode());
        self::assertSame([7], $seen);

        $this->conn->executeStatement(
            'DELETE FROM sand_test_tenant_member WHERE org_id = ? AND user_id = ?',
            [7, 'user-seven'],
        );
        $called = false;
        $second = $this->dispatchFor('user-seven', 7, static function () use (&$called): Response {
            $called = true;

            return new Response(204);
        });

        self::assertFalse($called);
        self::assertSame(403, $second->getStatusCode());
        self::assertSame('ORG_CONTEXT_FORBIDDEN', self::body($second)['code'] ?? null);
    }

    public function testCrossOrganizationAccessIsDeniedByRealDatabaseMembership(): void
    {
        $called = false;
        $response = $this->dispatchFor('user-seven', 8, static function () use (&$called): Response {
            $called = true;

            return new Response(204);
        });

        self::assertFalse($called);
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_FORBIDDEN', self::body($response)['code'] ?? null);
    }

    public function testDisabledOrganizationIsDeniedAfterMembershipRead(): void
    {
        $response = $this->dispatchFor('user-seven', 9, static fn (): Response => new Response(204));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('ORG_CONTEXT_DISABLED', self::body($response)['code'] ?? null);
    }

    private function createTenantTables(): void
    {
        $this->conn->executeStatement(
            'CREATE TABLE IF NOT EXISTS sand_test_tenant_org ('
            . ' id bigint NOT NULL,'
            . ' status integer NOT NULL,'
            . ' CONSTRAINT pk_sand_test_tenant_org PRIMARY KEY (id))',
        );
        $this->conn->executeStatement(
            'CREATE TABLE IF NOT EXISTS sand_test_tenant_member ('
            . ' org_id bigint NOT NULL,'
            . ' user_id varchar(64) NOT NULL,'
            . ' CONSTRAINT pk_sand_test_tenant_member PRIMARY KEY (org_id, user_id))',
        );
    }

    private function seedTenants(): void
    {
        $this->conn->executeStatement('DELETE FROM sand_test_tenant_member');
        $this->conn->executeStatement('DELETE FROM sand_test_tenant_org');
        foreach ([7 => 1, 8 => 1, 9 => 2] as $orgId => $status) {
            $this->conn->insert('sand_test_tenant_org', ['id' => $orgId, 'status' => $status]);
        }
        foreach ([[7, 'user-seven'], [8, 'user-eight'], [9, 'user-seven']] as [$orgId, $userId]) {
            $this->conn->insert('sand_test_tenant_member', ['org_id' => $orgId, 'user_id' => $userId]);
        }
    }

    /** @param callable(Request): Response $handler */
    private function dispatchFor(string $userId, int $orgId, callable $handler): Response
    {
        $middleware = new OrgContextMiddleware(new DatabaseTenantProvider($this->conn));
        $request = new Request(
            'GET /api/admin/v1/me HTTP/1.1' . "\r\n"
            . 'Host: example.test' . "\r\n"
            . 'X-Request-Id: req-org-db-0001' . "\r\n"
            . 'X-Org-Id: ' . $orgId . "\r\n\r\n",
        );
        Context::reset();
        try {
            (new RequestContextStore())->set(new AuthRequestContext(new AuthenticatedUser($userId, 1), 'req-org-db-0001'));

            return $middleware->process($request, $handler);
        } finally {
            Context::destroy();
        }
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        $decoded = json_decode($response->rawBody(), true);
        if (!is_array($decoded)) {
            return [];
        }
        $result = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                return [];
            }
            $result[$key] = $value;
        }

        return $result;
    }
}

/** 集成测试专用的 SandIAM 形态 provider：每次解析都直接读真实数据库成员关系。 */
final readonly class DatabaseTenantProvider implements TenantContextProviderInterface
{
    public function __construct(private Connection $conn)
    {
    }

    public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
    {
        $orgId = $input->requestedOrgId;
        if ($orgId === null) {
            throw OrgContextException::required();
        }
        $member = $this->conn->fetchAssociative(
            'SELECT org_id FROM sand_test_tenant_member WHERE org_id = ? AND user_id = ?',
            [$orgId, $input->userId],
        );
        if (!is_array($member)) {
            throw OrgContextException::forbidden();
        }
        $tenant = $this->conn->fetchAssociative(
            'SELECT id, status FROM sand_test_tenant_org WHERE id = ?',
            [$orgId],
        );
        if (!is_array($tenant)) {
            throw OrgContextException::forbidden();
        }
        if (!is_numeric($tenant['status'] ?? null) || (int) $tenant['status'] !== 1) {
            throw OrgContextException::disabled();
        }

        return new ScopedOrgContext($orgId);
    }
}
