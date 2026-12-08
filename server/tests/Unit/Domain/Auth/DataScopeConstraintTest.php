<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Auth;

use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\DataScopeConstraint;

final class DataScopeConstraintTest extends TestCase
{
    public function testAllScopeHasNoConstraint(): void
    {
        $constraint = DataScopeConstraint::allowAll();

        self::assertFalse($constraint->isDenied());
        self::assertTrue($constraint->allowsUser(99, 88));
        self::assertSame('1=1', $constraint->buildCondition('u.id', 'u.dept_id')->sql);
    }

    public function testSelfScopeOnlyAllowsSelf(): void
    {
        $constraint = DataScopeConstraint::restrict(7, null, [], []);

        self::assertTrue($constraint->allowsUser(7, 20));
        self::assertFalse($constraint->allowsUser(8, 20));
        $sql = $constraint->buildCondition('u.id', 'u.dept_id');
        self::assertSame('(u.id = :data_scope_self)', $sql->sql);
        self::assertSame(['data_scope_self' => 7], $sql->params);
    }

    public function testDepartmentTreeAndCustomScopesMergeAsUnion(): void
    {
        $constraint = DataScopeConstraint::restrict(null, 10, [10, 11, 12], [20, 21]);

        self::assertTrue($constraint->allowsDept(10));
        self::assertTrue($constraint->allowsDept(11));
        self::assertTrue($constraint->allowsDept(21));
        self::assertFalse($constraint->allowsDept(22));
        $sql = $constraint->buildCondition('u.id', 'u.dept_id', 'scope');
        self::assertSame('(u.dept_id = :scope_dept OR u.dept_id IN (:scope_tree) OR u.dept_id IN (:scope_custom))', $sql->sql);
        self::assertSame([
            'scope_dept' => 10,
            'scope_tree' => [10, 11, 12],
            'scope_custom' => [20, 21],
        ], $sql->params);
        self::assertSame(ArrayParameterType::INTEGER, $sql->types['scope_tree']);
        self::assertSame(ArrayParameterType::INTEGER, $sql->types['scope_custom']);
        self::assertStringNotContainsString('11', explode(':', $sql->sql)[0]);
    }

    public function testEmptyUnionFailsClosed(): void
    {
        $constraint = DataScopeConstraint::restrict(null, null, [], []);

        self::assertTrue($constraint->isDenied());
        self::assertFalse($constraint->allowsUser(1, 1));
        self::assertSame('1=0', $constraint->buildCondition('u.id', 'u.dept_id')->sql);
    }

    public function testUnsafeColumnNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DataScopeConstraint::restrict(1, null, [], [])->buildCondition('u.id OR 1=1', 'u.dept_id');
    }

    public function testDuplicateAndNonPositiveIdsAreRejectedOrRemoved(): void
    {
        $constraint = DataScopeConstraint::restrict(null, 10, [10, 10, 11], [20, 20]);

        self::assertSame([10, 11], $constraint->ownDeptTreeIds);
        self::assertSame([20], $constraint->customDeptIds);
        $this->expectException(\InvalidArgumentException::class);
        DataScopeConstraint::restrict(null, 0, [], []);
    }
}
