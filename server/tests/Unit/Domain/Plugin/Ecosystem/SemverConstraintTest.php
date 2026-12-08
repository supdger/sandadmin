<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Plugin\Ecosystem;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Plugin\Ecosystem\SemverConstraint;

/** 语义化版本约束解析：比较符、^、~、通配符、连字符区间与 ||。 */
final class SemverConstraintTest extends TestCase
{
    public function testExactVersionMatchesOnlyItself(): void
    {
        $constraint = SemverConstraint::parse('1.2.3');

        self::assertTrue($constraint->satisfies('1.2.3'));
        self::assertFalse($constraint->satisfies('1.2.4'));
    }

    public function testComparatorSetMatchesIntersection(): void
    {
        $constraint = SemverConstraint::parse('>=1.2.0 <2.0.0');

        self::assertTrue($constraint->satisfies('1.9.9'));
        self::assertFalse($constraint->satisfies('2.0.0'));
        self::assertFalse($constraint->satisfies('1.1.9'));
    }

    public function testCaretFollowsSemverCompatibility(): void
    {
        self::assertTrue(SemverConstraint::parse('^1.2.3')->satisfies('1.9.0'));
        self::assertFalse(SemverConstraint::parse('^1.2.3')->satisfies('2.0.0'));
        self::assertTrue(SemverConstraint::parse('^0.2.3')->satisfies('0.2.9'));
        self::assertFalse(SemverConstraint::parse('^0.2.3')->satisfies('0.3.0'));
        self::assertFalse(SemverConstraint::parse('^0.0.3')->satisfies('0.0.4'));
        self::assertTrue(SemverConstraint::parse('^0')->satisfies('0.9.9'));
        self::assertFalse(SemverConstraint::parse('^0')->satisfies('1.0.0'));
        self::assertTrue(SemverConstraint::parse('^0.0')->satisfies('0.0.9'));
        self::assertFalse(SemverConstraint::parse('^0.0')->satisfies('0.1.0'));
    }

    public function testTildeAndWildcardMatchExpectedBounds(): void
    {
        self::assertTrue(SemverConstraint::parse('~1.2.3')->satisfies('1.2.9'));
        self::assertFalse(SemverConstraint::parse('~1.2.3')->satisfies('1.3.0'));
        self::assertTrue(SemverConstraint::parse('1.2.x')->satisfies('1.2.8'));
        self::assertFalse(SemverConstraint::parse('1.2.x')->satisfies('1.3.0'));
        self::assertTrue(SemverConstraint::parse('1.x')->satisfies('1.9.0'));
        self::assertTrue(SemverConstraint::parse('1.x.x')->satisfies('1.9.0'));
        self::assertFalse(SemverConstraint::parse('1.x.x')->satisfies('2.0.0'));
    }

    public function testHyphenAndOrGroupsMatch(): void
    {
        self::assertTrue(SemverConstraint::parse('1.0.0 - 1.9.9')->satisfies('1.9.9'));
        self::assertFalse(SemverConstraint::parse('1.0.0 - 1.9.9')->satisfies('2.0.0'));
        $either = SemverConstraint::parse('<1.0.0 || >=2.0.0');
        self::assertTrue($either->satisfies('0.9.9'));
        self::assertTrue($either->satisfies('2.0.0'));
        self::assertFalse($either->satisfies('1.5.0'));
    }

    public function testInvalidConstraintRejected(): void
    {
        foreach (['', 'abc', '>=', '^x.y.z', '1.2.3-rc1', '>=1.x', '1.*.3', '*.1', '1.x.2', '1.2.x.x', 'x.x.x.x'] as $constraint) {
            self::assertFalse(SemverConstraint::isValid($constraint), $constraint);
        }
    }
}
