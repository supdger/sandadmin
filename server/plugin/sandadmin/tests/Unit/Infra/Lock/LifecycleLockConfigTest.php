<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\LifecycleLeasePolicy;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;

/**
 * 校验 config/locks.php 中生命周期锁资源登记与默认策略值。
 */
final class LifecycleLockConfigTest extends TestCase
{
    public function testConfigRegistersLifecycleResourcesAndDefaults(): void
    {
        $path = dirname(__DIR__, 4) . '/config/locks.php';
        self::assertFileExists($path);

        /** @var mixed $loaded */
        $loaded = require $path;
        self::assertIsArray($loaded);
        self::assertArrayHasKey('resources', $loaded);
        self::assertArrayHasKey('lifecycle', $loaded);
        self::assertIsArray($loaded['resources']);
        self::assertIsArray($loaded['lifecycle']);

        $registry = LockRegistry::fromArray($loaded['resources']);
        $lifecycle = $registry->resource(LifecycleLeasePolicy::LIFECYCLE_RESOURCE);
        self::assertSame(LockResource::BACKEND_DATABASE, $lifecycle->backend());

        $release = $registry->resource(LifecycleLeasePolicy::RELEASE_RESOURCE);
        self::assertSame(LockResource::BACKEND_DATABASE, $release->backend());

        $policy = LifecycleLeasePolicy::fromArray($loaded['lifecycle']);
        self::assertSame(30000, $policy->ttlMs);
        self::assertSame(5000, $policy->renewIntervalMs);
        self::assertSame(5000, $policy->heartbeatIntervalMs);
        self::assertSame(15000, $policy->heartbeatWarnMs);
        self::assertSame(5000, $policy->migrationWaitMs);
        self::assertFalse($policy->allowQueue);
    }

    public function testPolicyRejectsQueuing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LifecycleLeasePolicy::fromArray(['allow_queue' => true]);
    }

    public function testPolicyRejectsInvalidTtlRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LifecycleLeasePolicy::fromArray(['ttl_ms' => 4000]);
    }

    public function testPolicyRejectsWarnAboveTtl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LifecycleLeasePolicy::fromArray([
            'ttl_ms' => 15000,
            'heartbeat_warn_ms' => 15000,
        ]);
    }
}
