<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Cache\CacheBudget;
use Sandadmin\Infra\Cache\CacheCircuit;
use Sandadmin\Infra\Cache\CacheLookup;
use Sandadmin\Infra\Cache\CacheMaintenanceWorker;
use Sandadmin\Infra\Cache\CachePrewarmDataset;
use Sandadmin\Infra\Cache\FallbackCache;
use Sandadmin\Infra\Cache\RedisHealthProbe;
use Sandadmin\Infra\Cache\DatabaseCacheStore;
use Sandadmin\Infra\Cache\PreparedCacheKey;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Tests\Support\FakeNodeCommand;

/**
 * 预热激活真库验证：签核白名单、Redis 入口健康、整批复读元数据、
 * 同版本失败重跑撤旧激活。需要 SAND_TEST_DB_URL 指向含 0009/0010 的临时库。
 */
final class CachePrewarmTest extends TestCase
{
    private static ?string $url = null;

    private ?Connection $conn = null;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        self::$url = $url;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->conn->executeStatement('DELETE FROM sand_system_cache');
        $this->conn->executeStatement('DELETE FROM sand_system_lock');
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    /**
     * @param list<array{business_key: string, payload: string|null}> $entries
     * @return array{domain: string, schema_version: string, release_version: string, dataset_digest: string, max_entries: int, max_bytes: int}
     */
    private function allowEntry(array $entries = [['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]): array
    {
        return [
            'domain' => 'dict',
            'schema_version' => 'v1',
            'release_version' => '1.1.0',
            'dataset_digest' => CachePrewarmDataset::computeDatasetDigest($entries),
            'max_entries' => 10,
            'max_bytes' => 1024 * 1024,
        ];
    }

    /**
     * 测试显式进入私有受信匹配路径，模拟编译配置加载后的白名单；
     * 生产代码不能直接把调用方数组当白名单传入。
     *
     * @param list<array<string, mixed>> $allowlist
     * @param array<string, mixed> $candidate
     */
    private static function trustedDataset(array $allowlist, array $candidate): CachePrewarmDataset
    {
        $method = new \ReflectionMethod(CachePrewarmDataset::class, 'fromAllowlist');
        $dataset = $method->invoke(null, $allowlist, $candidate);
        self::assertInstanceOf(CachePrewarmDataset::class, $dataset);

        return $dataset;
    }

    /** @param list<array{business_key: string, payload: string|null}> $entries */
    private function dataset(array $entries = [['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]): CachePrewarmDataset
    {
        $allow = $this->allowEntry($entries);

        return self::trustedDataset([$allow], $allow);
    }

    private function lock(): DatabaseLeaseLock
    {
        self::assertNotNull($this->conn);

        return new DatabaseLeaseLock(
            $this->conn,
            LockRegistry::fromArray(['host.cache.prewarm' => ['backend' => 'database']]),
            str_repeat('p', 32),
        );
    }

    /** @param list<array{business_key: string, payload: string|null}> $entries */
    private function runPrewarm(array $entries, bool $redisHealthy = true, ?CachePrewarmDataset $dataset = null): void
    {
        self::assertNotNull($this->conn);
        (new CacheMaintenanceWorker())->prewarm(
            $this->conn,
            $this->lock(),
            $dataset ?? $this->dataset($entries),
            'deploy-test',
            'core',
            $entries,
            new class($redisHealthy) implements RedisHealthProbe {
                public function __construct(private readonly bool $healthy)
                {
                }

                public function isHealthy(): bool
                {
                    return $this->healthy;
                }
            },
            300,
        );
    }

    private function prepared(): PreparedCacheKey
    {
        return PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:list');
    }

    /**
     * @param list<string> $digests
     * @return array<string, array<string, mixed>>
     */
    private function rows(array $digests): array
    {
        self::assertNotNull($this->conn);

        return (new DatabaseCacheStore($this->conn))->findRows($digests);
    }

    public function testUnapprovedDatasetRejectedBeforeConstruction(): void
    {
        $candidate = $this->allowEntry();
        $candidate['dataset_digest'] = 'unapproved';

        $this->expectException(\InvalidArgumentException::class);
        self::trustedDataset([$this->allowEntry()], $candidate);
    }

    public function testSuccessfulPrewarmVerifiesRowsBeforeActivation(): void
    {
        $this->runPrewarm([['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]);
        $prepared = $this->prepared();
        $rows = $this->rows([$prepared->key()->digest(), $prepared->activationKey()->digest()]);

        self::assertArrayHasKey(bin2hex($prepared->key()->digest()), $rows);
        $activation = $rows[bin2hex($prepared->activationKey()->digest())] ?? null;
        self::assertIsArray($activation, '整批复读通过前不得写激活；通过后必须写激活');
        $payload = $activation['payload'] ?? null;
        if (is_resource($payload)) {
            $payload = stream_get_contents($payload);
        }
        self::assertIsString($payload);
        $meta = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($meta);
        self::assertTrue($meta['activated']);
        self::assertSame('1.1.0', $meta['release_version']);
        self::assertSame($this->allowEntry()['dataset_digest'], $meta['dataset_digest']);
        self::assertSame(1, $meta['key_count']);
        self::assertSame([bin2hex($prepared->key()->digest())], $meta['approved_key_digests']);
        self::assertIsString($meta['payload_sha256']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $meta['payload_sha256']);
    }

    public function testRedisUnhealthyRerunRemovesOldActivationAndWritesNothing(): void
    {
        $this->runPrewarm([['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]);
        $prepared = $this->prepared();
        $activationHex = bin2hex($prepared->activationKey()->digest());
        self::assertArrayHasKey($activationHex, $this->rows([$prepared->activationKey()->digest()]));

        try {
            $this->runPrewarm(
                [['business_key' => 'color:list', 'payload' => '{"colors":["blue"]}']],
                false,
                $this->dataset(),
            );
            self::fail('Redis 不健康必须拒绝预热重跑');
        } catch (LockUnavailable $error) {
            self::assertSame('redis_unhealthy', $error->reason());
        }

        self::assertArrayNotHasKey(
            $activationHex,
            $this->rows([$prepared->activationKey()->digest()]),
            '失败重跑严禁残留同版本旧激活记录',
        );
    }

    public function testInvalidRerunRemovesOldActivation(): void
    {
        $this->runPrewarm([['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]);
        $prepared = $this->prepared();
        $activationHex = bin2hex($prepared->activationKey()->digest());

        try {
            $this->runPrewarm(
                [
                    ['business_key' => 'color:list', 'payload' => '{"colors":["blue"]}'],
                    ['business_key' => 'color:list', 'payload' => '{"colors":["green"]}'],
                ],
                true,
                $this->dataset(),
            );
            self::fail('重复业务键必须拒绝预热重跑');
        } catch (\InvalidArgumentException) {
            // 预期拒绝
        }

        self::assertArrayNotHasKey(
            $activationHex,
            $this->rows([$prepared->activationKey()->digest()]),
            '入口校验失败的重跑也必须撤掉同版本旧激活记录',
        );
    }


    public function testInterruptedPrewarmAfterFirstBatchCommitStaysUnreadable(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            self::fail('预热中断真库测试必须依赖 pcntl/posix  fork 出独立写进程');
        }
        $entries = [];
        for ($index = 1; $index <= 101; $index++) {
            $entries[] = [
                'business_key' => 'color:' . str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'payload' => '{"color":' . $index . '}',
            ];
        }
        $allow = $this->allowEntry($entries);
        $allow['max_entries'] = 101;
        $allow['dataset_digest'] = CachePrewarmDataset::computeDatasetDigest($entries);
        $dataset = self::trustedDataset([$allow], $allow);
        $url = self::$url;
        self::assertIsString($url);

        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid, '无法 fork 预热写进程');
        if ($pid === 0) {
            try {
                SnowflakeRuntime::reset();
                $nodeCommand = new FakeNodeCommand();
                $window = $nodeCommand->acquire(100);
                SnowflakeRuntime::mount(new LeasedSnowflake(
                    new SnowflakeGenerator(100),
                    $window,
                    $nodeCommand,
                    10,
                    getmypid() ?: 1,
                ));
                $childConn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
                $childLock = new DatabaseLeaseLock(
                    $childConn,
                    LockRegistry::fromArray(['host.cache.prewarm' => ['backend' => 'database']]),
                    str_repeat('q', 32),
                );
                (new CacheMaintenanceWorker())->prewarm(
                    $childConn,
                    $childLock,
                    $dataset,
                    'deploy-test',
                    'core',
                    $entries,
                    new class implements RedisHealthProbe {
                        public function isHealthy(): bool
                        {
                            return true;
                        }
                    },
                    300,
                );
                posix_kill((int) posix_getpid(), SIGKILL);
            } catch (\Throwable $error) {
                file_put_contents('/tmp/sand-prewarm-child-error.log', $error::class . ': ' . $error->getMessage() . "
" . $error->getTraceAsString());
                posix_kill((int) posix_getpid(), SIGKILL);
            }
        }

        $firstBatchVisible = false;
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $count = $this->conn?->fetchOne('SELECT COUNT(*) FROM sand_system_cache');
            if ((is_int($count) || (is_string($count) && ctype_digit($count))) && (int) $count >= 100) {
                $firstBatchVisible = true;
                break;
            }
            usleep(10_000);
        }
        self::assertTrue($firstBatchVisible, '首批预热行必须先真实提交并对另一连接可见');
        posix_kill($pid, SIGKILL);
        $status = 0;
        pcntl_waitpid($pid, $status);

        $count = $this->conn?->fetchOne('SELECT COUNT(*) FROM sand_system_cache');
        self::assertTrue(is_int($count) || (is_string($count) && ctype_digit($count)));
        self::assertSame(100, (int) $count, '进程中断后只允许保留已确认提交的首批，次批不得补写');
        $activation = PreparedCacheKey::create($allow, 'deploy-test', 'core', PreparedCacheKey::ACTIVATION_SENTINEL)->activationKey();
        self::assertArrayNotHasKey(
            bin2hex($activation->digest()),
            $this->rows([$activation->digest()]),
            '首批后中断不得留下激活哨兵；半批数据即使未过期也不可读',
        );
    }

    public function testTamperedCandidatePayloadRejectedAgainstSignedDigest(): void
    {
        $approvedDataset = $this->dataset([['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('dataset_digest');
        $this->runPrewarm(
            [['business_key' => 'color:list', 'payload' => '{"colors":["tampered"]}']],
            true,
            $approvedDataset,
        );
    }

    public function testSameReleaseVersionShrinkRevokesOldDatasetAndBlocksRemovedKey(): void
    {
        $conn = $this->conn;
        self::assertNotNull($conn);
        $entriesAB = [
            ['business_key' => 'color:list', 'payload' => '{"colors":["red"]}'],
            ['business_key' => 'color:removed', 'payload' => '{"colors":["legacy"]}'],
        ];
        $allowAB = $this->allowEntry($entriesAB);
        $this->runPrewarm($entriesAB, true, $this->dataset($entriesAB));

        $clock = static fn (): float => 1000.0;
        $fallback = new FallbackCache(
            new DatabaseCacheStore($conn),
            new CacheBudget($clock, 32, 32, 16),
            new CacheCircuit($clock),
        );
        $oldA = PreparedCacheKey::create($allowAB, 'deploy-test', 'core', 'color:list');
        $oldB = PreparedCacheKey::create($allowAB, 'deploy-test', 'core', 'color:removed');
        self::assertSame(CacheLookup::HIT, $fallback->lookup($oldA)->status());
        self::assertSame(CacheLookup::HIT, $fallback->lookup($oldB)->status());

        // 同一发布版本 1.1.0 从 A+B 缩集到 A：重跑预热必须撤掉旧摘要激活并覆写唯一发布版哨兵
        $entriesA = [
            ['business_key' => 'color:list', 'payload' => '{"colors":["red"]}'],
        ];
        $allowA = $this->allowEntry($entriesA);
        self::assertSame($allowAB['release_version'], $allowA['release_version']);
        self::assertNotSame($allowAB['dataset_digest'], $allowA['dataset_digest']);
        $this->runPrewarm($entriesA, true, $this->dataset($entriesA));

        $newA = PreparedCacheKey::create($allowA, 'deploy-test', 'core', 'color:list');
        $newB = PreparedCacheKey::create($allowA, 'deploy-test', 'core', 'color:removed');
        self::assertSame(CacheLookup::HIT, $fallback->lookup($newA)->status(), '缩集后的新 A 必须可读');
        self::assertSame(CacheLookup::UNAVAILABLE, $fallback->lookup($oldB)->status(), '同发布版缩集后旧摘要 B 必须不可再读');
        self::assertSame(CacheLookup::UNAVAILABLE, $fallback->lookup($newB)->status(), '缩集移除的键 B 按新摘要也必须不可读');
        self::assertSame(CacheLookup::UNAVAILABLE, $fallback->lookup($oldA)->status(), '旧摘要 A 的激活记录已被撤销，不得再读');
    }
}
