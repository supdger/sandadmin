<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 缓存读写面：lookup 五态语义见 CacheLookup。put/delete 不抛连接异常——
 * 缓存是可丢弃副本，写失败由有限 TTL 与熔断收敛，调用方不得依赖写确认做正确性判断。
 */
interface CacheStore
{
    public function lookup(CacheKey $key): CacheLookup;

    public function put(CacheKey $key, CacheValue $value, int $ttlSeconds): void;

    public function delete(CacheKey $key): void;
}
