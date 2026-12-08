<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Infra\Tenancy\OrgScopedCache;
use Sandadmin\Tests\Support\ArrayCache;

final class OrgScopedCacheTest extends TestCase
{
    public function testWritesAndReadsThroughCurrentOrgPrefix(): void
    {
        $inner = new ArrayCache();
        $cache = new OrgScopedCache($inner, new ScopedOrgContext(7));

        self::assertTrue($cache->set('dict:locale', 'zh'));
        self::assertSame('zh', $cache->get('dict:locale'));
        self::assertTrue($cache->has('dict:locale'));
        self::assertSame(['org:7:dict:locale' => 'zh'], $inner->all());
        self::assertTrue($cache->delete('dict:locale'));
        self::assertFalse($cache->has('dict:locale'));
    }

    public function testTwoOrganizationsCannotReadOrOverwriteEachOther(): void
    {
        $inner = new ArrayCache();
        $seven = new OrgScopedCache($inner, new ScopedOrgContext(7));
        $eight = new OrgScopedCache($inner, new ScopedOrgContext(8));

        $seven->set('profile', 'org-seven');
        $eight->set('profile', 'org-eight');

        self::assertSame('org-seven', $seven->get('profile'));
        self::assertSame('org-eight', $eight->get('profile'));
        self::assertSame([
            'org:7:profile' => 'org-seven',
            'org:8:profile' => 'org-eight',
        ], $inner->all());

        $eight->delete('profile');
        self::assertSame('org-seven', $seven->get('profile'));
        self::assertNull($eight->get('profile'));
    }

    public function testRejectsDirectForeignOrgKeysOnEveryOperation(): void
    {
        $cache = new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7));
        $foreign = 'org:8:profile';

        foreach ([
            static fn (): mixed => $cache->get($foreign),
            static fn (): bool => $cache->set($foreign, 'x'),
            static fn (): bool => $cache->delete($foreign),
            static fn (): bool => $cache->has($foreign),
            static fn (): iterable => $cache->getMultiple([$foreign]),
            static fn (): bool => $cache->setMultiple([$foreign => 'x']),
            static fn (): bool => $cache->deleteMultiple([$foreign]),
        ] as $operation) {
            try {
                $operation();
                self::fail('跨组织缓存键应拒绝');
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
    }

    public function testMultipleOperationsKeepBusinessKeysOutsideAndScopedKeysInside(): void
    {
        $inner = new ArrayCache();
        $cache = new OrgScopedCache($inner, new ScopedOrgContext(7));

        self::assertTrue($cache->setMultiple(['a' => 1, 'b' => 2, 'null-value' => null]));
        self::assertSame(
            ['a' => 1, 'b' => 2, 'null-value' => null, 'missing' => 'fallback'],
            $cache->getMultiple(['a', 'b', 'null-value', 'missing'], 'fallback'),
        );
        self::assertSame(['org:7:a' => 1, 'org:7:b' => 2, 'org:7:null-value' => null], $inner->all());
        self::assertTrue($cache->deleteMultiple(['a', 'b', 'null-value']));
        self::assertSame([], $inner->all());
    }

    public function testWholeCacheClearIsRefusedBecauseItWouldCrossOrganizations(): void
    {
        $cache = new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7));

        $this->expectException(OrgKeyException::class);
        $cache->clear();
    }
}
