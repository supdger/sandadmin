<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Tenancy;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;
use Sandadmin\Domain\Tenancy\ScopedOrgContext;
use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Sandadmin\Domain\Tenancy\SingleRequestContext;
use Sandadmin\Http\OrgContextStore;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Tests\Support\FileKit;
use Webman\Context;

final class OrgKeyGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::destroy();
    }

    public function testPreparesAndAcceptsCurrentOrgKeys(): void
    {
        $org = new ScopedOrgContext(7);

        self::assertSame('org:7:dict:locale', OrgKeyGuard::prepareCacheKey($org, 'dict:locale'));
        self::assertSame('org:7:dict:locale', OrgKeyGuard::requireCacheKey($org, 'org:7:dict:locale'));
        self::assertSame('org/7/exports/a.bin', OrgKeyGuard::prepareStorageKey($org, 'exports/a.bin'));
        self::assertSame('org/7/exports/a.bin', OrgKeyGuard::requireStorageKey($org, 'org/7/exports/a.bin'));
    }

    public function testAcceptsSingleOrgDefaultNamespace(): void
    {
        $org = new SingleOrgContext();

        self::assertSame('default:perm:user:7', OrgKeyGuard::prepareCacheKey($org, 'perm:user:7'));
        self::assertSame('default/files/a.bin', OrgKeyGuard::prepareStorageKey($org, 'files/a.bin'));
    }

    public function testRejectsMissingAndCrossOrgCachePrefixes(): void
    {
        $org = new ScopedOrgContext(7);
        foreach (['dict:locale', 'org:8:dict:locale', 'default:dict:locale', ':org:7:dict'] as $key) {
            try {
                OrgKeyGuard::requireCacheKey($org, $key);
                self::fail('跨组织或缺前缀缓存键应拒绝：' . $key);
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
    }

    public function testRejectsUnsafeCacheBusinessKeys(): void
    {
        $org = new ScopedOrgContext(7);
        $cases = [
            '',
            ' org',
            'org ',
            "org\nkey",
            str_repeat('a', 513),
            'dict:org:8:locale',
        ];
        foreach ($cases as $key) {
            try {
                OrgKeyGuard::prepareCacheKey($org, $key);
                self::fail('非法缓存键应拒绝');
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
    }

    public function testRejectsMissingCrossOrgAndTraversalStorageKeys(): void
    {
        $org = new ScopedOrgContext(7);
        $cases = [
            'exports/a.bin',
            'org/8/exports/a.bin',
            'org/7/../secret',
            'org/7//a.bin',
            'org/7/exports\\a.bin',
            'org/7/org/8/a.bin',
        ];
        foreach ($cases as $key) {
            try {
                OrgKeyGuard::requireStorageKey($org, $key);
                self::fail('跨组织或危险存储键应拒绝：' . $key);
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
    }

    public function testRejectsMalformedOrgPrefixes(): void
    {
        foreach (['org:7', 'ORG:7:', 'org:7/:'] as $prefix) {
            try {
                OrgKeyGuard::assertCachePrefix($prefix);
                self::fail('畸形缓存前缀应拒绝');
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
        foreach (['org/7', 'org//7/', 'org/../7/', 'ORG/7/'] as $prefix) {
            try {
                OrgKeyGuard::assertStoragePrefix($prefix);
                self::fail('畸形存储前缀应拒绝');
            } catch (OrgKeyException $error) {
                self::assertInstanceOf(OrgKeyException::class, $error);
            }
        }
    }

    public function testScopedLocalStorageWritesAndReadsOnlyCurrentOrgKeys(): void
    {
        $root = FileKit::scratchRoot();
        try {
            $org = new ScopedOrgContext(7);
            $contexts = self::bindOrg($org);
            $storage = LocalFileStorage::openScoped($root, $org, $contexts);
            $stream = FileKit::stream('tenant-file');
            $key = $storage->writeStream($stream);
            fclose($stream);

            self::assertMatchesRegularExpression('/\Aorg\/7\/[a-f0-9]{32}\z/', $key);
            self::assertTrue($storage->exists($key));
            self::assertFileExists($storage->localPath($key));

            $objectName = substr($key, strlen('org/7/'));
            foreach ([$objectName, 'org/8/' . $objectName, 'org/7/../' . $objectName] as $foreignKey) {
                try {
                    $storage->exists($foreignKey);
                    self::fail('非当前组织存储键应拒绝');
                } catch (FileException) {
                }
            }
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testScopedLocalStorageDeleteRejectsCrossOrgKey(): void
    {
        $root = FileKit::scratchRoot();
        try {
            $org = new ScopedOrgContext(7);
            $contexts = self::bindOrg($org);
            $storage = LocalFileStorage::openScoped($root, $org, $contexts);
            $stream = FileKit::stream('tenant-file');
            $key = $storage->writeStream($stream);
            fclose($stream);
            $foreignKey = 'org/8/' . substr($key, strlen('org/7/'));

            try {
                $storage->delete($foreignKey);
                self::fail('跨组织删除应拒绝');
            } catch (FileException) {
            }
            self::assertTrue($storage->exists($key));
        } finally {
            FileKit::removeTree($root);
        }
    }

    public function testStorageObjectHeldAfterRequestEndIsRejected(): void
    {
        $root = FileKit::scratchRoot();
        try {
            $org = new ScopedOrgContext(7);
            $contexts = self::bindOrg($org);
            $storage = LocalFileStorage::openScoped($root, $org, $contexts);
            $stream = FileKit::stream('tenant-file');
            $key = $storage->writeStream($stream);
            fclose($stream);

            Context::destroy();
            try {
                $storage->exists($key);
                self::fail('请求结束后持有的旧存储对象应拒绝');
            } catch (OrgContextException $error) {
                self::assertSame('ORG_CONTEXT_REQUIRED', $error->errorCode());
            }
        } finally {
            FileKit::removeTree($root);
        }
    }

    private static function bindOrg(ScopedOrgContext $org): OrgContextStore
    {
        Context::reset();
        $contexts = new OrgContextStore();
        $contexts->set(new SingleRequestContext($org, 'req-storage-test'));

        return $contexts;
    }
}
