<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\Tenancy\OrgScopedCache;
use Sandadmin\Tests\Support\ArrayCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Webman\Context;

final class OrgScopedCacheTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testWritesAndReadsThroughCurrentOrgPrefix(): void
    {
        $inner = new ArrayCache();
        $physicalKeys = [];
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($inner, &$physicalKeys): void {
            $org = new ScopedOrgContext(7);
            $cache = new OrgScopedCache($inner, $org, $contexts);

            self::assertTrue($cache->set('dict:locale', 'zh'));
            self::assertSame('zh', $cache->get('dict:locale'));
            self::assertTrue($cache->has('dict:locale'));
            $physicalKeys = array_keys($inner->all());
            self::assertTrue($cache->delete('dict:locale'));
            self::assertFalse($cache->has('dict:locale'));
        });

        self::assertCount(1, $physicalKeys);
        self::assertMatchesRegularExpression('/\Asandorg_[A-Za-z0-9_-]+\z/', $physicalKeys[0]);
    }

    public function testTwoOrganizationsCannotReadOrOverwriteEachOther(): void
    {
        $inner = new ArrayCache();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($inner): void {
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(7), $contexts);
            $cache->set('profile', 'org-seven');
        });
        self::scoped(new ScopedOrgContext(8), static function (OrgContextStore $contexts) use ($inner): void {
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(8), $contexts);
            $cache->set('profile', 'org-eight');
        });

        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($inner): void {
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(7), $contexts);
            self::assertSame('org-seven', $cache->get('profile'));
        });
        self::scoped(new ScopedOrgContext(8), static function (OrgContextStore $contexts) use ($inner): void {
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(8), $contexts);
            self::assertSame('org-eight', $cache->get('profile'));
        });
        self::assertCount(2, $inner->all());
        foreach (array_keys($inner->all()) as $key) {
            self::assertMatchesRegularExpression('/\Asandorg_[A-Za-z0-9_-]+\z/', $key);
        }
    }

    public function testRejectsDirectForeignOrgKeysOnEveryOperation(): void
    {
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts): void {
            $cache = new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7), $contexts);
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
        });
    }

    public function testMultipleOperationsKeepBusinessKeysOutsideAndScopedKeysInside(): void
    {
        $inner = new ArrayCache();
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use ($inner): void {
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(7), $contexts);

            self::assertTrue($cache->setMultiple(['a' => 1, 'b' => 2, 'null-value' => null]));
            self::assertSame(
                ['a' => 1, 'b' => 2, 'null-value' => null, 'missing' => 'fallback'],
                $cache->getMultiple(['a', 'b', 'null-value', 'missing'], 'fallback'),
            );
            foreach (array_keys($inner->all()) as $key) {
                self::assertMatchesRegularExpression('/\Asandorg_[A-Za-z0-9_-]+\z/', $key);
            }
            self::assertTrue($cache->deleteMultiple(['a', 'b', 'null-value']));
            self::assertSame([], $inner->all());
        });
    }

    public function testWholeCacheClearIsRefusedBecauseItWouldCrossOrganizations(): void
    {
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts): void {
            $cache = new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7), $contexts);

            try {
                $cache->clear();
                self::fail('整仓清空应拒绝');
            } catch (OrgKeyException $error) {
                self::assertSame('组织隔离缓存不允许整仓清空', $error->getMessage());
            }
        });
    }

    public function testObjectHeldAfterRequestEndIsRejected(): void
    {
        $cache = self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts): OrgScopedCache {
            return new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7), $contexts);
        });

        $this->expectException(OrgContextException::class);
        $cache->get('profile');
    }

    public function testObjectFromAnotherActiveOrganizationIsRejected(): void
    {
        $cache = null;
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts) use (&$cache): void {
            $cache = new OrgScopedCache(new ArrayCache(), new ScopedOrgContext(7), $contexts);
        });

        self::assertInstanceOf(OrgScopedCache::class, $cache);
        $this->expectException(OrgContextException::class);
        self::scoped(new ScopedOrgContext(8), static function () use ($cache): void {
            $cache->get('profile');
        });
    }

    public function testRealPsr16AdapterAcceptsEncodedKeysWithReservedBusinessCharacters(): void
    {
        self::scoped(new ScopedOrgContext(7), static function (OrgContextStore $contexts): void {
            $inner = new Psr16Cache(new ArrayAdapter());
            $cache = new OrgScopedCache($inner, new ScopedOrgContext(7), $contexts);
            $businessKey = 'dict:{locale}/(backend)\\@v1:中文';

            self::assertTrue($cache->set($businessKey, 'zh'));
            self::assertSame('zh', $cache->get($businessKey));
            self::assertTrue($cache->has($businessKey));
            self::assertTrue($cache->delete($businessKey));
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
        $requestContext = new SingleRequestContext($org, 'req-cache-test');
        $contexts->set($requestContext);
        try {
            return $callback($contexts);
        } finally {
            $requestContext->clear();
            $contexts->clear();
            Context::destroy();
        }
    }
}
