<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use Sandadmin\Bootstrap\LegacyIdGuard;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\LegacyIdPolicy;

/** 启动装配：compat 不触库也装配同一份进程内不可变策略。 */
final class LegacyIdGuardTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = [];
        foreach (['DB_LEGACY_SNOWFLAKE_MODE', 'DB_LEGACY_SNOWFLAKE_FLOOR', 'DB_LEGACY_SNOWFLAKE_EVIDENCE', 'DB_LEGACY_SNOWFLAKE_TABLES', 'DB_LEGACY_SNOWFLAKE_TASK_RUN', 'DB_LEGACY_SNOWFLAKE_DRAIN_FILE'] as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
        LegacyIdPolicy::resetForTests();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        LegacyIdPolicy::resetForTests();
    }

    public function testCompatPolicyIsMountedOnceAtProcessStartup(): void
    {
        LegacyIdGuard::start(null);
        $mounted = LegacyIdPolicy::current();
        self::assertFalse($mounted->isLeased());
        self::assertFalse(LegacyIdPolicy::current()->isLeased());
        self::assertSame($mounted->evidenceReference(), LegacyIdPolicy::current()->evidenceReference());
    }
}
