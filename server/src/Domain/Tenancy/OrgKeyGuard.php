<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 缓存/存储键组织前缀强制校验。所有租户数据键只能由当前 OrgContext
 * 生成或按当前 OrgContext 复核；跨组织、缺前缀、路径穿越和内嵌组织段一律拒放。
 */
final class OrgKeyGuard
{
    private const MAX_KEY_BYTES = 512;

    private const CONTROL_PATTERN = '/[\x00-\x1F\x7F]/';

    private const CACHE_PREFIX_PATTERN = '/\A[a-z0-9][a-z0-9:_-]*:\z/';

    private const STORAGE_PREFIX_PATTERN = '/\A[a-z0-9][a-z0-9\/_-]*\/\z/';

    public static function prepareCacheKey(OrgContextInterface $org, string $businessKey): string
    {
        self::assertCacheBusinessKey($businessKey);

        return self::requireCacheKey($org, $org->cachePrefix() . $businessKey);
    }

    public static function requireCacheKey(OrgContextInterface $org, string $key): string
    {
        $prefix = $org->cachePrefix();
        self::assertCachePrefix($prefix);
        if (!str_starts_with($key, $prefix)) {
            throw new OrgKeyException('缓存键缺少当前组织前缀');
        }
        $businessKey = substr($key, strlen($prefix));
        self::assertCacheBusinessKey($businessKey);

        return $key;
    }

    public static function prepareStorageKey(OrgContextInterface $org, string $businessKey): string
    {
        self::assertStorageBusinessKey($businessKey);

        return self::requireStorageKey($org, $org->storagePrefix() . $businessKey);
    }

    public static function requireStorageKey(OrgContextInterface $org, string $key): string
    {
        $prefix = $org->storagePrefix();
        self::assertStoragePrefix($prefix);
        if (!str_starts_with($key, $prefix)) {
            throw new OrgKeyException('存储键缺少当前组织前缀');
        }
        $businessKey = substr($key, strlen($prefix));
        self::assertStorageBusinessKey($businessKey);

        return $key;
    }

    public static function assertCachePrefix(string $prefix): void
    {
        if (strlen($prefix) > 128 || preg_match(self::CACHE_PREFIX_PATTERN, $prefix) !== 1 || str_contains($prefix, '..')) {
            throw new OrgKeyException('缓存键组织前缀格式不正确');
        }
    }

    public static function assertStoragePrefix(string $prefix): void
    {
        if (
            strlen($prefix) > 128
            || preg_match(self::STORAGE_PREFIX_PATTERN, $prefix) !== 1
            || str_contains($prefix, '..')
            || str_contains($prefix, '//')
        ) {
            throw new OrgKeyException('存储键组织前缀格式不正确');
        }
    }

    private static function assertCacheBusinessKey(string $key): void
    {
        self::assertKeyBytes($key);
        if (preg_match(self::CONTROL_PATTERN, $key) === 1 || trim($key) !== $key) {
            throw new OrgKeyException('缓存键含非法字符');
        }
        if (preg_match('~(?:^|:)org:\d+(?:$|:)~', $key) === 1) {
            throw new OrgKeyException('缓存键不能内嵌组织段');
        }
    }

    private static function assertStorageBusinessKey(string $key): void
    {
        self::assertKeyBytes($key);
        if (
            preg_match(self::CONTROL_PATTERN, $key) === 1
            || trim($key) !== $key
            || str_contains($key, '\\')
            || str_starts_with($key, '/')
            || str_ends_with($key, '/')
            || str_contains($key, '//')
        ) {
            throw new OrgKeyException('存储键含非法字符');
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new OrgKeyException('存储键含路径穿越段');
            }
        }
        if (preg_match('~(?:^|/)org/\d+(?:$|/)~', $key) === 1) {
            throw new OrgKeyException('存储键不能内嵌组织段');
        }
    }

    private static function assertKeyBytes(string $key): void
    {
        if ($key === '') {
            throw new OrgKeyException('键业务段不能为空');
        }
        if (strlen($key) > self::MAX_KEY_BYTES) {
            throw new OrgKeyException('键业务段超过长度上限');
        }
    }
}
