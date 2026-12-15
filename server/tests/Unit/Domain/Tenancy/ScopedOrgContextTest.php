<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;

final class ScopedOrgContextTest extends TestCase
{
    public function testExposesOrgScopedPrefixesAndShard(): void
    {
        $context = new ScopedOrgContext(7, 'org-shard-a');

        self::assertSame(7, $context->orgId());
        self::assertSame('org-shard-a', $context->shardKey());
        self::assertSame('org:7:', $context->cachePrefix());
        self::assertSame('org/7/', $context->storagePrefix());
    }

    public function testUsesDefaultShardWhenNotSpecified(): void
    {
        self::assertSame('default', (new ScopedOrgContext(7))->shardKey());
    }

    public function testRejectsInvalidOrgIdAndShardKey(): void
    {
        try {
            new ScopedOrgContext(0);
            self::fail('组织号 0 应拒绝');
        } catch (\InvalidArgumentException $error) {
            self::assertInstanceOf(\InvalidArgumentException::class, $error);
        }
        foreach (['', 'Org', 'org shard', 'org/shard', '-org'] as $shard) {
            try {
                new ScopedOrgContext(7, $shard);
                self::fail('畸形分片键应拒绝');
            } catch (\InvalidArgumentException $error) {
                self::assertInstanceOf(\InvalidArgumentException::class, $error);
            }
        }
    }
}
