<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgSqlIsolation;

final class OrgSqlIsolationTest extends TestCase
{
    private const TABLES = ['sand_org_user'];

    public function testAllowsParameterizedCurrentOrgReadWrite(): void
    {
        $safe = [
            'SELECT id, name FROM sand_org_user WHERE org_id = ? AND delete_time IS NULL',
            'SELECT id FROM sand_org_user WHERE org_id=:org_id AND id = :id ORDER BY id',
            'UPDATE sand_org_user SET name = ? WHERE org_id = ? AND id = ?',
            'DELETE FROM sand_org_user WHERE org_id = :org_id AND id = :id',
            'INSERT INTO sand_org_user (org_id, name) VALUES (?, ?)',
            'INSERT INTO sand_org_user (org_id, name) VALUES (:org_id, :name)',
        ];

        foreach ($safe as $sql) {
            self::assertSame([], OrgSqlIsolation::inspect($sql, self::TABLES), $sql);
        }
    }

    public function testRejectsScopedTableAccessWithoutOrgFilter(): void
    {
        $violations = OrgSqlIsolation::inspect('SELECT id, org_id FROM sand_org_user', self::TABLES);

        self::assertContains('组织隔离读写必须有 org_id = ? 或 org_id = :org_id 参数条件', $violations);
    }

    public function testRejectsMissingOrgColumnOnScopedTable(): void
    {
        foreach (['sand_org_user', 'public.sand_org_user', '"public"."sand_org_user"'] as $table) {
            $violations = OrgSqlIsolation::inspect('SELECT id, name FROM ' . $table . ' WHERE delete_time IS NULL', self::TABLES);

            self::assertContains('访问组织隔离表但没有 org_id 条件', $violations, $table);
        }
    }

    public function testRejectsNullRangeSetAndLiteralOrgPredicates(): void
    {
        $cases = [
            'SELECT id FROM sand_org_user WHERE org_id IS NULL',
            'SELECT id FROM sand_org_user WHERE org_id IS NOT NULL',
            'SELECT id FROM sand_org_user WHERE org_id != ?',
            'SELECT id FROM sand_org_user WHERE org_id IN (?, ?)',
            'SELECT id FROM sand_org_user WHERE org_id NOT IN (?)',
            'SELECT id FROM sand_org_user WHERE org_id BETWEEN ? AND ?',
            'SELECT id FROM sand_org_user WHERE org_id > ?',
            'SELECT id FROM sand_org_user WHERE org_id = 7',
            'SELECT id FROM sand_org_user WHERE org_id = \'7\'',
            'SELECT id FROM sand_org_user WHERE org_id = :tenant_id',
            'UPDATE sand_org_user SET org_id = ? WHERE id = ?',
        ];

        foreach ($cases as $sql) {
            self::assertNotSame([], OrgSqlIsolation::inspect($sql, self::TABLES), $sql);
        }
    }

    public function testRejectsOrBypassAndUnionMixing(): void
    {
        $cases = [
            'SELECT id FROM sand_org_user WHERE org_id = ? OR owner_id = ?',
            'SELECT id FROM sand_org_user WHERE org_id = ? UNION SELECT id FROM sand_org_user WHERE org_id = ?',
        ];

        foreach ($cases as $sql) {
            $violations = OrgSqlIsolation::inspect($sql, self::TABLES);
            self::assertNotSame([], $violations, $sql);
        }
    }

    public function testRejectsUnsafeInsertShapes(): void
    {
        $cases = [
            'INSERT INTO sand_org_user (name) VALUES (?)',
            'INSERT INTO sand_org_user (org_id, name) VALUES (7, ?)',
            'INSERT INTO sand_org_user (org_id, name) SELECT org_id, name FROM sand_org_user WHERE org_id = ?',
            'INSERT INTO sand_org_user (org_id, name) VALUES (?, ?), (?, ?)',
        ];

        foreach ($cases as $sql) {
            self::assertNotSame([], OrgSqlIsolation::inspect($sql, self::TABLES), $sql);
        }
    }

    public function testRejectsSqlFragmentsThatCouldBeConcatenatedAroundTheGate(): void
    {
        $cases = [
            'WHERE org_id = ?',
            ' AND org_id IS NULL',
            'SET org_id = ?',
            'FROM sand_org_user WHERE org_id = ?',
        ];

        foreach ($cases as $sql) {
            self::assertSame(['组织隔离 SQL 不允许拆成分段拼接，必须保留完整可校验语句'], OrgSqlIsolation::inspect($sql, self::TABLES), $sql);
        }
        self::assertSame([], OrgSqlIsolation::inspect('org_id', self::TABLES));
    }

    public function testRequiresOneCurrentOrgPredicateForEveryJoinAndSubqueryReference(): void
    {
        $underFiltered = [
            'SELECT u.id FROM sand_org_user u JOIN sand_org_user m ON m.id = u.manager_id WHERE u.org_id = ?',
            'SELECT u.id FROM sand_org_user u WHERE u.org_id = ? AND EXISTS (SELECT 1 FROM sand_org_user m WHERE m.org_id = u.org_id)',
        ];
        foreach ($underFiltered as $sql) {
            $violations = OrgSqlIsolation::inspect($sql, self::TABLES);
            self::assertContains('JOIN 或子查询里的每处组织表引用都必须各有一条当前组织等值参数条件', $violations, $sql);
        }

        self::assertSame(
            [],
            OrgSqlIsolation::inspect(
                'SELECT u.id FROM sand_org_user u JOIN sand_org_user m ON m.id = u.manager_id AND m.org_id = ? WHERE u.org_id = ?',
                self::TABLES,
            ),
        );
        self::assertSame(
            [],
            OrgSqlIsolation::inspect(
                'SELECT u.id FROM sand_org_user u WHERE u.org_id = ? AND EXISTS (SELECT 1 FROM sand_org_user m WHERE m.org_id = ?)',
                self::TABLES,
            ),
        );
    }

    public function testRejectsMixedOrgParameterStyles(): void
    {
        $violations = OrgSqlIsolation::inspect(
            'SELECT u.id FROM sand_org_user u JOIN sand_org_user m ON m.id = u.manager_id AND m.org_id = :org_id WHERE u.org_id = ?',
            self::TABLES,
        );

        self::assertContains('组织隔离 SQL 不允许混用命名与位置组织参数', $violations);
    }

    public function testIgnoresOrdinaryHostSqlWithoutOrgColumns(): void
    {
        self::assertSame([], OrgSqlIsolation::inspect('SELECT id, name FROM sand_system_role WHERE id = ?', self::TABLES));
        self::assertSame([], OrgSqlIsolation::inspect('UPDATE sand_system_role SET name = ? WHERE id = ?', self::TABLES));
    }
}
