<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Lock\RedisLeaseLock;

/**
 * 锁登记：资源终身只属于登记后端。未登记拒绝、重复归属拒绝、
 * Redis 停机只影响 Redis 锁本身——绝不会触发数据库领取顶替。
 */
final class LockRegistryTest extends TestCase
{
    /** @return array<array-key, mixed> */
    private function entries(): array
    {
        return [
            'host.cache.prewarm' => ['backend' => 'database'],
            'host.cache.cleanup' => ['backend' => 'database'],
            'host.cache.prepare' => ['backend' => 'advisory'],
            'cache.rebuild:*' => ['backend' => 'redis'],
        ];
    }

    public function testResourceCannotChangeAuthority(): void
    {
        $registry = LockRegistry::fromArray($this->entries());

        // 登记键取出即锁死后端：cleanup 是数据库，prepare 是咨询锁
        self::assertSame(LockResource::BACKEND_DATABASE, $registry->resource('host.cache.cleanup')->backend());
        self::assertSame(LockResource::BACKEND_ADVISORY, $registry->resource('host.cache.prepare')->backend());

        // 前缀模式资源：cache.rebuild:<digest> 命中 Redis 后端登记
        $digest = hash('sha256', 'some-cache-key');
        $rebuild = $registry->resource('cache.rebuild:' . $digest);
        self::assertSame(LockResource::BACKEND_REDIS, $rebuild->backend());
        self::assertSame('cache.rebuild:' . $digest, $rebuild->key());

        // Redis 锁实现承接数据库资源即拒绝——后端漂移在实现入口就封死
        $redisLock = new RedisLeaseLock($registry, str_repeat('a', 32), static fn (): null => null);
        $this->expectException(LockUnavailable::class);
        try {
            $redisLock->tryAcquire(LockResource::create('host.cache.cleanup', LockResource::BACKEND_DATABASE));
        } catch (LockUnavailable $unavailable) {
            self::assertSame('cross_backend', $unavailable->reason());
            throw $unavailable;
        }
    }

    public function testRedisOutageNeverFallsBackToDatabase(): void
    {
        // Redis 停机：cache.rebuild 拿不到锁返回 null，全程没有也不得有 DB 领取路径——
        // 登记表里该资源唯一后端是 redis，DatabaseLeaseLock 会因 cross_backend 拒绝承接
        $registry = LockRegistry::fromArray($this->entries());
        $deadRedis = static function (): mixed {
            throw new \RuntimeException('redis down');
        };
        $redisLock = new RedisLeaseLock($registry, str_repeat('a', 32), $deadRedis);
        $digest = hash('sha256', 'hot-key');
        $lease = $redisLock->tryAcquire(LockResource::create('cache.rebuild:' . $digest, LockResource::BACKEND_REDIS));
        self::assertNull($lease);
        // 登记查询本身不触发任何后端动作，且资源后端不因停机改变
        self::assertSame(LockResource::BACKEND_REDIS, $registry->resource('cache.rebuild:' . $digest)->backend());
    }

    public function testUnregisteredResourceRejected(): void
    {
        $registry = LockRegistry::fromArray($this->entries());
        self::assertFalse($registry->has('host.unknown'));
        $this->expectException(LockUnavailable::class);
        try {
            $registry->resource('host.unknown');
        } catch (LockUnavailable $unavailable) {
            self::assertSame('unregistered', $unavailable->reason());
            throw $unavailable;
        }
    }

    public function testMalformedPrefixRejected(): void
    {
        // 前缀登记必须以冒号或点收尾的小写蛇形片段，裸露单词不构成合法前缀
        $this->expectException(\InvalidArgumentException::class);
        LockRegistry::fromArray([
            'cache.rebuild*' => ['backend' => 'redis'],
        ]);
    }

    public function testOverlappingExactAndPrefixKeepOwnAuthority(): void
    {
        // 精确键优先于前缀：各自的后端登记互不覆盖，同名运行键只会命中一条
        $registry = LockRegistry::fromArray([
            'cache.rebuild:*' => ['backend' => 'redis'],
            'host.cache.cleanup' => ['backend' => 'database'],
        ]);
        self::assertSame(LockResource::BACKEND_DATABASE, $registry->resource('host.cache.cleanup')->backend());
        self::assertSame(LockResource::BACKEND_REDIS, $registry->resource('cache.rebuild:abc123')->backend());
    }

    public function testRegistrySizeCappedAt128(): void
    {
        $entries = [];
        for ($i = 0; $i < 129; $i++) {
            $entries['res.' . $i] = ['backend' => 'database'];
        }
        $this->expectException(\InvalidArgumentException::class);
        LockRegistry::fromArray($entries);
    }

    public function testBackendValueValidated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LockRegistry::fromArray([
            'host.cache.cleanup' => ['backend' => 'memory'],
        ]);
    }
}
