<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Cache;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Cache\CacheAccess;
use Sandadmin\Infra\Cache\CacheBudget;
use Sandadmin\Infra\Cache\CacheCircuit;
use Sandadmin\Infra\Cache\CacheKey;
use Sandadmin\Infra\Cache\CacheLookup;
use Sandadmin\Infra\Cache\CacheValue;
use Sandadmin\Infra\Cache\DatabaseCacheStore;
use Sandadmin\Infra\Cache\FallbackCache;
use Sandadmin\Infra\Cache\PreparedCacheKey;
use Sandadmin\Infra\Cache\RedisCacheStore;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\RedisLeaseLock;

/** 行源可替换的 DB 副本：单测不连真库，预热行以夹具数组注入。 */
final class StubCacheStore extends DatabaseCacheStore
{
    /** @param array<string, array{payload: string|null}> $rows digest hex => row */
    public function __construct(private readonly array $rows)
    {
        // 不调父构造：本类覆盖唯一会被调用的 findRows，dialect/conn 永不触达
    }

    public function findRows(array $digests): array
    {
        $out = [];
        foreach ($digests as $digest) {
            $hex = bin2hex($digest);
            if (isset($this->rows[$hex])) {
                $out[$hex] = [
                    'id' => '1',
                    'cache_key' => $digest,
                    'payload' => $this->rows[$hex]['payload'],
                    'expire_time' => '2099-01-01 00:00:00.000+00',
                ];
            }
        }

        return $out;
    }
}

/**
 * 缓存状态机：loader 只在 Redis 健康且持有重建锁时被调用；
 * 白名单预热键按版本隔离，错版本与自然 miss 都不回源；
 * 空值占位 TTL 短于正值 TTL 且带 ±5% 抖动，载荷有 32768 字节上限。
 */
final class CacheAccessTest extends TestCase
{
    /** @var array<string, string> */
    private array $redisValues = [];

    /** @var array<string, int> */
    private array $redisTtl = [];

    private float $fakeNow = 1000.0;

    /** @return \Closure(string, list<string>): mixed */
    private function redisCommand(): \Closure
    {
        return \Closure::fromCallable([$this, 'fakeRedisCommand']);
    }

    /** @param list<string> $args */
    private function fakeRedisCommand(string $command, array $args): mixed
    {
        $name = strtoupper($command);
        if ($name === 'GET') {
            return $this->redisValues[$args[0]] ?? null;
        }
        if ($name === 'DEL') {
            unset($this->redisValues[$args[0]], $this->redisTtl[$args[0]]);

            return 1;
        }
        if ($name === 'SET') {
            $hasNx = in_array('NX', $args, true);
            if ($hasNx && isset($this->redisValues[$args[0]])) {
                return null;
            }
            $this->redisValues[$args[0]] = (string) $args[1];
            foreach (['EX', 'PX'] as $unit) {
                $pos = array_search($unit, $args, true);
                if (is_int($pos) && isset($args[$pos + 1])) {
                    $this->redisTtl[$args[0]] = (int) $args[$pos + 1];
                }
            }

            return 'OK';
        }
        if ($name === 'EVAL') {
            // 续租/释放 Lua 的极简语义：token 匹配才动作；参数序同 EVAL script numkeys key argv...
            $key = $args[2] ?? '';
            $token = $args[3] ?? '';
            if (($this->redisValues[$key] ?? null) === $token) {
                if (str_contains((string) $args[0], 'PEXPIRE')) {
                    return 1;
                }
                unset($this->redisValues[$key]);

                return 1;
            }

            return 0;
        }

        return null;
    }

    private function lockRegistry(): LockRegistry
    {
        return LockRegistry::fromArray([
            'host.cache.prewarm' => ['backend' => 'database'],
            'host.cache.cleanup' => ['backend' => 'database'],
            'host.cache.prepare' => ['backend' => 'advisory'],
            'cache.rebuild:*' => ['backend' => 'redis'],
        ]);
    }

    private function key(string $domain = 'dict', string $schema = 'v1', string $data = 'd1', string $biz = 'color:list'): CacheKey
    {
        return CacheKey::create('deploy-test', $domain, 'core', $schema, $data, $biz);
    }

    /** @param array<string, array{payload: string|null}> $rows */
    private function access(array $rows, ?CacheCircuit $circuit = null): CacheAccess
    {
        $redis = new RedisCacheStore($this->redisCommand());
        $rebuild = new RedisLeaseLock($this->lockRegistry(), str_repeat('a', 32), $this->redisCommand(), fn (): float => $this->fakeNow);
        $circuit = $circuit ?? new CacheCircuit(fn (): float => $this->fakeNow);
        $fallback = new FallbackCache(
            new StubCacheStore($rows),
            // 单测不考预算本身：给到包络上限，避免令牌桶干扰状态机断言
            new CacheBudget(fn (): float => $this->fakeNow, 32, 32, 16),
            new CacheCircuit(fn (): float => $this->fakeNow),
        );

        return new CacheAccess(
            $redis,
            $rebuild,
            $circuit,
            $fallback,
            300,
            60,
            function (int $microseconds): void {
                $this->fakeNow += $microseconds / 1_000_000;
            },
        );
    }

    /** @return array{domain: string, schema_version: string, dataset_digest: string, max_entries: int, max_bytes: int} */
    private function allowEntry(string $schema = 'v1', string $digest = 'd1'): array
    {
        return [
            'domain' => 'dict',
            'schema_version' => $schema,
            'dataset_digest' => $digest,
            'release_version' => '1.1.0',
            'max_entries' => 100,
            'max_bytes' => 1024 * 1024,
        ];
    }

    public function testFallbackMissNeverInvokesLoader(): void
    {
        // Redis 熔断 open：兜底 DB 也是 miss 时 loader 计数必须保持零
        $circuit = new CacheCircuit(fn (): float => $this->fakeNow);
        $circuit->reportFailure();
        self::assertSame(CacheCircuit::OPEN, $circuit->state());
        $access = $this->access([], $circuit);
        $prepared = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:list');
        $loads = 0;
        $lookup = $access->rememberPrepared($prepared, static function () use (&$loads): string {
            $loads++;

            return '{"a":1}';
        });
        self::assertSame(0, $loads);
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());

        // 普通键在熔断期同样不得触源
        $lookup = $access->remember($this->key(), static function () use (&$loads): string {
            $loads++;

            return '{"a":1}';
        });
        self::assertSame(0, $loads);
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
    }

    public function testOnlyPreparedMatchingVersionCanBeRead(): void
    {
        $correct = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:list');
        $staleKey = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'stale:item');
        $rows = [
            bin2hex($correct->key()->digest()) => ['payload' => '{"colors":["red"]}'],
            bin2hex($staleKey->key()->digest()) => ['payload' => '{"stale":true}'],
            bin2hex($correct->activationKey()->digest()) => ['payload' => json_encode([
                'activated' => true,
                'release_version' => $correct->releaseVersion(),
                'dataset_digest' => $correct->datasetDigest(),
                'approved_key_digests' => [bin2hex($correct->key()->digest())],
            ], JSON_THROW_ON_ERROR)],
        ];
        // 熔断 open 强制走兜底路径
        $circuit = new CacheCircuit(fn (): float => $this->fakeNow);
        $circuit->reportFailure();
        $access = $this->access($rows, $circuit);

        // 版本匹配且在已验批次清单内的白名单键：兜底 hit，载荷原样返回
        $lookup = $access->rememberPrepared($correct, static function (): ?string {
            self::fail('兜底命中时 loader 不得被调用');
        });
        self::assertSame(CacheLookup::HIT, $lookup->status());
        self::assertSame('database', $lookup->layer());
        self::assertSame('{"colors":["red"]}', $lookup->value()?->raw());

        // 同版本缩集后旧残留键 B：数据行仍在库但不在新激活批次 approved_key_digests 内，必须不可读
        $staleLoads = 0;
        $staleLookup = $access->rememberPrepared($staleKey, static function () use (&$staleLoads): ?string {
            $staleLoads++;

            return null;
        });
        self::assertSame(CacheLookup::UNAVAILABLE, $staleLookup->status());
        self::assertSame(0, $staleLoads);

        // schema 版本错配：摘要不同 → DB 无此行 → 不可用且不回源
        $wrongSchema = PreparedCacheKey::create($this->allowEntry('v2'), 'deploy-test', 'core', 'color:list');
        $loads = 0;
        $lookup = $access->rememberPrepared($wrongSchema, static function () use (&$loads): ?string {
            $loads++;

            return null;
        });
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame(0, $loads);

        // 数据版本错配同理隔离
        $wrongDataset = PreparedCacheKey::create($this->allowEntry('v1', 'd2'), 'deploy-test', 'core', 'color:list');
        $lookup = $access->rememberPrepared($wrongDataset, static function () use (&$loads): ?string {
            $loads++;

            return null;
        });
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame(0, $loads);

        // 无激活哨兵的版本（预热未完成）：即使数据行存在也不可读
        $rowsNoActivation = [
            bin2hex($correct->key()->digest()) => ['payload' => '{"colors":["red"]}'],
        ];
        $coldCircuit = new CacheCircuit(fn (): float => $this->fakeNow);
        $coldCircuit->reportFailure();
        $coldAccess = $this->access($rowsNoActivation, $coldCircuit);
        $lookup = $coldAccess->rememberPrepared($correct, static function () use (&$loads): ?string {
            $loads++;

            return null;
        });
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame(0, $loads);
    }

    public function testNegativeTtlAndPayloadLimits(): void
    {
        $access = $this->access([]);
        $key = $this->key();

        // 空值占位：loader 返回 null 时写入 'N' 形态，TTL 在 60s ±5% 抖动带内
        $loads = 0;
        $lookup = $access->remember($key, static function () use (&$loads): ?string {
            $loads++;

            return null;
        });
        self::assertSame(1, $loads);
        self::assertSame(CacheLookup::HIT, $lookup->status());
        self::assertTrue($lookup->value()?->isNegative());
        $redisKey = $key->redisKey();
        self::assertArrayHasKey($redisKey, $this->redisValues);
        self::assertSame('N', $this->redisValues[$redisKey]);
        $ttl = $this->redisTtl[$redisKey] ?? 0;
        self::assertGreaterThanOrEqual(57, $ttl);
        self::assertLessThanOrEqual(63, $ttl);

        // 占位命中：第二次不再回源，状态是 negative_hit
        $lookup = $access->remember($key, static function () use (&$loads): ?string {
            $loads++;

            return null;
        });
        self::assertSame(1, $loads);
        self::assertSame(CacheLookup::NEGATIVE_HIT, $lookup->status());

        // 正值 TTL 同样在 ±5% 抖动带内，且最少一秒
        $coldAccess = $this->access([]);
        $detailKey = $this->key('dict', 'v1', 'd1', 'color:detail');
        $lookup = $coldAccess->remember($detailKey, static fn (): string => '{"c":"red"}');
        self::assertSame(CacheLookup::HIT, $lookup->status());
        $ttl = $this->redisTtl[$detailKey->redisKey()] ?? 0;
        self::assertGreaterThanOrEqual(285, $ttl);
        self::assertLessThanOrEqual(315, $ttl);

        // 载荷上限：32768 字节合法，32769 拒绝；非 JSON 拒绝
        $ok = CacheValue::payload(json_encode(['pad' => str_repeat('x', 32700)], JSON_THROW_ON_ERROR));
        self::assertFalse($ok->isNegative());
        $this->expectException(\InvalidArgumentException::class);
        CacheValue::payload(str_repeat('x', 32769));
    }

    public function testPayloadMustBeJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CacheValue::payload('not-json{');
    }
}
