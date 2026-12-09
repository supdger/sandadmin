<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Setup;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Auth\WeakPasswordList;
use Sandadmin\Infra\Setup\PasswordPolicy;
use Sandadmin\Infra\Setup\SetupException;

/** 安装初始口令：长度、字母数字、弱表与生成器自检。 */
final class PasswordPolicyTest extends TestCase
{
    public function testRejectsWeakShape(): void
    {
        $rejected = 0;
        foreach (['short1a', 'onlyletters', '12345678901'] as $password) {
            try {
                PasswordPolicy::assertStrong($password, null);
            } catch (SetupException) {
                $rejected++;
            }
        }
        self::assertSame(3, $rejected);
    }

    public function testRejectsListedWeakPassword(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'sand-weak-');
        self::assertIsString($file);
        file_put_contents($file, "Password123\n");
        try {
            $weakPasswords = WeakPasswordList::fromFile($file);
            $this->expectException(SetupException::class);
            $this->expectExceptionMessage('太常见');
            PasswordPolicy::assertStrong('password123', $weakPasswords);
        } finally {
            unlink($file);
        }
    }

    public function testGeneratedPasswordAlwaysSatisfiesPolicy(): void
    {
        for ($index = 0; $index < 100; $index++) {
            $password = PasswordPolicy::generate();
            self::assertSame(18, strlen($password));
            PasswordPolicy::assertStrong($password, null);
        }
    }

    public function testAcceptsStrongPassword(): void
    {
        PasswordPolicy::assertStrong('aB3xY9zQ!mnop', null);
        self::addToAssertionCount(1);
    }
}
