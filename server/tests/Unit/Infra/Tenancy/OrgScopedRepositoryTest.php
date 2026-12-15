<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Tenancy\OrgScopedRepository;
use Webman\Context;

final class OrgScopedRepositoryTest extends TestCase
{
    private const TABLES = ['sand_org_user'];

    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testBindsNamedOrgParameterAndRejectsCallerSuppliedOrg(): void
    {
        $connection = self::connectionWithRows();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($connection): void {
            $repository = new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts);
            $row = $repository->fetchAssociative(
                'SELECT id, name FROM sand_org_user WHERE org_id = :org_id AND name = :name',
                ['name' => 'seven'],
            );

            self::assertIsArray($row);
            self::assertSame(1, is_numeric($row['id'] ?? null) ? (int) $row['id'] : -1);

            try {
                $repository->fetchAssociative(
                    'SELECT id FROM sand_org_user WHERE org_id = :org_id AND name = :name',
                    ['name' => 'seven', 'org_id' => 8],
                );
                self::fail('调用方注入 org_id 应拒绝');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('org_id 只能由组织仓储注入', $error->getMessage());
            }
        });
    }

    public function testBindsEveryPositionalJoinAndSubqueryOrgParameterInOrder(): void
    {
        $connection = self::connectionWithRows();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($connection): void {
            $repository = new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts);
            $rows = $repository->fetchAll(
                'SELECT u.id FROM sand_org_user u JOIN sand_org_user m ON m.id = u.manager_id AND m.org_id = ? WHERE u.org_id = ? AND u.name = ?',
                ['seven'],
            );
            self::assertCount(1, $rows);
            self::assertSame(1, is_numeric($rows[0]['id'] ?? null) ? (int) $rows[0]['id'] : -1);

            $subqueryRows = $repository->fetchAll(
                'SELECT u.id FROM sand_org_user u WHERE u.org_id = ? AND EXISTS (SELECT 1 FROM sand_org_user m WHERE m.org_id = ? AND m.id = u.manager_id)',
            );
            self::assertCount(1, $subqueryRows);
        });
    }

    public function testInjectsInsertOrgValueAndRejectsParameterMismatch(): void
    {
        $connection = self::connectionWithRows();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($connection): void {
            $repository = new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts);
            $repository->executeStatement(
                'INSERT INTO sand_org_user (org_id, manager_id, name) VALUES (?, ?, ?)',
                [1, 'inserted'],
            );
            $row = $connection->fetchAssociative('SELECT org_id, manager_id, name FROM sand_org_user WHERE name = ?', ['inserted']);
            self::assertIsArray($row);
            self::assertSame(7, is_numeric($row['org_id'] ?? null) ? (int) $row['org_id'] : -1);
            self::assertSame(1, is_numeric($row['manager_id'] ?? null) ? (int) $row['manager_id'] : -1);

            foreach ([[], [1], [1, 'x', 'extra']] as $wrongParams) {
                try {
                    $repository->executeStatement(
                        'INSERT INTO sand_org_user (org_id, manager_id, name) VALUES (?, ?, ?)',
                        $wrongParams,
                    );
                    self::fail('参数数量不匹配应拒绝');
                } catch (\InvalidArgumentException $error) {
                    self::assertSame('组织隔离 SQL 参数数量不匹配', $error->getMessage());
                }
            }
        });
    }

    public function testRejectsUnderFilteredJoinBeforeAnyDatabaseCall(): void
    {
        $connection = self::connectionWithRows();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($connection): void {
            $repository = new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts);

            try {
                $repository->fetchAll(
                    'SELECT u.id FROM sand_org_user u JOIN sand_org_user m ON m.id = u.manager_id WHERE u.org_id = ?',
                );
                self::fail('JOIN 缺组织条件应拒绝');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('JOIN 或子查询里的每处组织表引用都必须各有一条当前组织等值参数条件', $error->getMessage());
            }
        });
    }

    public function testRepositoryHeldAfterRequestEndIsRejected(): void
    {
        $connection = self::connectionWithRows();
        $repository = self::scoped(
            new ScopedOrgContext(7),
            static fn (OrgContextStore $contexts): OrgScopedRepository => new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts),
        );

        $this->expectException(OrgContextException::class);
        $repository->fetchAll('SELECT id FROM sand_org_user WHERE org_id = ?');
    }

    public function testRepositoryFromAnotherActiveOrganizationIsRejected(): void
    {
        $connection = self::connectionWithRows();
        $repository = null;
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($connection, &$repository): void {
            $repository = new OrgScopedRepository($connection, new ScopedOrgContext(7), self::TABLES, $contexts);
        });

        self::assertInstanceOf(OrgScopedRepository::class, $repository);
        $this->expectException(OrgContextException::class);
        self::scoped(new ScopedOrgContext(8), static function () use ($repository): void {
            $repository->fetchAll('SELECT id FROM sand_org_user WHERE org_id = ?');
        });
    }

    /**
     * @template T
     * @param callable(OrgContextStore): T $callback
     * @return T
     */
    private static function scoped(OrgContextInterface $org, callable $callback): mixed
    {
        Context::reset();
        $contexts = new OrgContextStore();
        $requestContext = new SingleRequestContext($org, 'req-repository-test');
        $contexts->set($requestContext);
        try {
            return $callback($contexts);
        } finally {
            $requestContext->clear();
            $contexts->clear();
            Context::destroy();
        }
    }

    private static function connectionWithRows(): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_org_user (id INTEGER PRIMARY KEY AUTOINCREMENT, org_id INTEGER NOT NULL, manager_id INTEGER NULL, name TEXT NOT NULL)');
        $connection->insert('sand_org_user', ['org_id' => 7, 'manager_id' => 1, 'name' => 'seven']);
        $connection->insert('sand_org_user', ['org_id' => 8, 'manager_id' => 2, 'name' => 'eight']);

        return $connection;
    }
}
