<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Tenancy\OrgScopedRepository;
use Sandadmin\Module\Org\OrgSql;
use Webman\Context;

/** 双组织真实数据库读写：仓储只注入当前组织，越组织行不可读也不可写。 */
final class OrgScopedRepositoryDbTest extends TestCase
{
    private const TABLE = 'sand_test_org_scoped_item';

    private Connection $conn;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 验证双组织真实隔离');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->conn->executeStatement(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . 'id bigint NOT NULL, org_id bigint NOT NULL, name varchar(64) NOT NULL,'
            . 'CONSTRAINT pk_sand_test_org_scoped_item PRIMARY KEY (id))',
        );
        $this->conn->executeStatement('DELETE FROM ' . self::TABLE);
        $this->conn->insert(self::TABLE, ['id' => 1, 'org_id' => 7, 'name' => '七号原值']);
        $this->conn->insert(self::TABLE, ['id' => 2, 'org_id' => 8, 'name' => '八号原值']);
    }

    protected function tearDown(): void
    {
        Context::destroy();
        if (isset($this->conn)) {
            $this->conn->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
            $this->conn->close();
        }
    }

    public function testDualOrganizationRowsReadAndWriteOnlyInsideTrustedOrganization(): void
    {
        self::scoped(new ScopedOrgContext(7), function (OrgContextStore $contexts): void {
            $repository = new OrgScopedRepository($this->conn, new ScopedOrgContext(7), [self::TABLE], $contexts);
            $rows = $repository->fetchAll('SELECT id, name FROM ' . self::TABLE . ' WHERE org_id = ? ORDER BY id');
            self::assertCount(1, $rows);
            self::assertSame('七号原值', $rows[0]['name'] ?? null);

            $repository->executeStatement('INSERT INTO ' . self::TABLE . ' (id, org_id, name) VALUES (?, ?, ?)', [3, '七号新写']);
            self::assertSame(7, OrgSql::int($this->conn->fetchOne('SELECT org_id FROM ' . self::TABLE . ' WHERE id = 3')));

            $repository->executeStatement('UPDATE ' . self::TABLE . ' SET name = ? WHERE org_id = ? AND name = ?', ['七号已改', '七号原值']);
            self::assertSame('七号已改', $this->conn->fetchOne('SELECT name FROM ' . self::TABLE . ' WHERE id = 1'));
            self::assertSame('八号原值', $this->conn->fetchOne('SELECT name FROM ' . self::TABLE . ' WHERE id = 2'));

            try {
                $repository->fetchAll('SELECT id FROM ' . self::TABLE);
                self::fail('缺当前组织条件的读必须拒绝');
            } catch (\InvalidArgumentException) {
            }
        });
    }

    /**
     * @param callable(OrgContextStore): mixed $callback
     */
    private static function scoped(OrgContextInterface $org, callable $callback): void
    {
        Context::reset();
        $contexts = new OrgContextStore();
        $requestContext = new SingleRequestContext($org, 'req-org-repository-db');
        $contexts->set($requestContext);
        try {
            $callback($contexts);
        } finally {
            $requestContext->clear();
            $contexts->clear();
            Context::destroy();
        }
    }
}
