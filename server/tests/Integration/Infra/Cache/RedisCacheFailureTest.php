<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Cache;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Cache\CacheAccess;
use Sandadmin\Infra\Cache\CacheBudget;
use Sandadmin\Infra\Cache\CacheCircuit;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Cache\RedisHealthProbe;
use Sandadmin\Infra\Cache\CachePrewarmDataset;
use Sandadmin\Infra\Cache\CacheMaintenanceWorker;
use Sandadmin\Infra\Cache\CacheLookup;
use Sandadmin\Infra\Cache\DatabaseCacheStore;
use Sandadmin\Infra\Cache\FallbackCache;
use Sandadmin\Infra\Cache\PreparedCacheKey;
use Sandadmin\Infra\Cache\RedisCacheStore;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\RedisLeaseLock;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/**
 * Redis 故障窗口的缓存行为：在单一真实 Redis 端点上执行「健康期 → 真实停机 → 真实重启恢复」。
 * 不改投其他端口、不伪造故障；断言身份/会话存储不被缓存路径触达、DB miss 零源表穿透、
 * 零切换数据库锁、限额与恢复回填。需要 SAND_TEST_DB_URL 与 SAND_TEST_REDIS_URL。
 */
final class RedisCacheFailureTest extends TestCase
{
    private static ?string $url = null;

    private ?Connection $conn = null;

    /** @var array<int, \Redis> */
    private array $redisConnections = [];

    private int $redisPort = 0;

    /** @var resource|null */
    private $redisProcess = null;

    private ?string $redisContainer = null;

    private string $redisWorkDir = '';

    private float $fakeNow = 1000.0;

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
            self::fail('需要 SAND_TEST_DB_URL 指向临时 PostgreSQL 或 MySQL 8.4');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->conn->executeStatement('DELETE FROM sand_system_cache');
        $this->fakeNow = 1000.0;
        if (!is_string(getenv('SAND_TEST_REDIS_URL')) || getenv('SAND_TEST_REDIS_URL') === '') {
            self::fail('需要 SAND_TEST_REDIS_URL 指向隔离 Redis');
        }
        $this->redisWorkDir = sys_get_temp_dir() . '/sand-redis-fail-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->redisWorkDir, 0o700, true);
        $this->redisPort = self::allocateLoopbackPort();
        $this->startRedisEndpoint();
        $this->redis(0)->flushDB();
        $this->redis(1)->flushDB();
    }

    protected function tearDown(): void
    {
        $this->closeRedisConnections();
        $this->destroyRedisEndpoint();
        if ($this->redisWorkDir !== '' && is_dir($this->redisWorkDir)) {
            foreach (glob($this->redisWorkDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->redisWorkDir);
        }
        $this->redisWorkDir = '';
        if ($this->conn instanceof Connection) {
            $this->conn->close();
            $this->conn = null;
        }
    }

    /** @return \Closure(string, list<string>): mixed */
    private function redisCommand(int $database): \Closure
    {
        return function (string $command, array $args) use ($database): mixed {
            try {
                $reply = $this->redis($database)->rawCommand($command, ...$args);
            } catch (\Throwable $error) {
                unset($this->redisConnections[$database]);
                throw $error;
            }
            if ($reply === false) {
                return null;
            }
            if ($reply === true && strtoupper($command) === 'SET') {
                return 'OK';
            }

            return $reply;
        };
    }

    private function redis(int $database): \Redis
    {
        if (isset($this->redisConnections[$database])) {
            return $this->redisConnections[$database];
        }
        $redis = new \Redis();
        if (!$redis->connect('127.0.0.1', $this->redisPort, 0.2)) {
            throw new \RuntimeException('redis endpoint unavailable: 127.0.0.1:' . $this->redisPort);
        }
        if (!$redis->select($database)) {
            throw new \RuntimeException('redis select failed on database ' . $database);
        }
        $this->redisConnections[$database] = $redis;

        return $redis;
    }

    private function closeRedisConnections(): void
    {
        foreach ($this->redisConnections as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
                // 停机窗口关闭旧句柄允许失败
            }
        }
        $this->redisConnections = [];
    }

    private function startRedisEndpoint(): void
    {
        if ($this->redisContainer !== null) {
            exec('docker start ' . escapeshellarg($this->redisContainer) . ' >/dev/null 2>&1', result_code: $code);
            self::assertSame(0, $code, '同端点重启 Redis 容器失败');
            $this->waitRedisReady();

            return;
        }
        if (self::hasBinary('redis-server')) {
            $command = sprintf(
                'exec redis-server --bind 127.0.0.1 --port %d --save "" --appendonly no --dir %s >/dev/null 2>&1',
                $this->redisPort,
                escapeshellarg($this->redisWorkDir),
            );
            $pipes = [];
            $process = proc_open($command, [], $pipes);
            self::assertIsResource($process, '启动隔离 redis-server 进程失败');
            $this->redisProcess = $process;
            $this->waitRedisReady();

            return;
        }
        $name = 'sand-redis-fail-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $command = sprintf(
            'docker run -d --name %s -p 127.0.0.1:%d:6379 redis:7 redis-server --save "" --appendonly no >/dev/null 2>&1',
            escapeshellarg($name),
            $this->redisPort,
        );
        exec($command, result_code: $code);
        self::assertSame(0, $code, '启动隔离 Redis 容器失败');
        $this->redisContainer = $name;
        $this->waitRedisReady();
    }

    private function stopRedisEndpoint(): void
    {
        $this->closeRedisConnections();
        if (is_resource($this->redisProcess)) {
            proc_terminate($this->redisProcess);
            proc_close($this->redisProcess);
            $this->redisProcess = null;
        } elseif ($this->redisContainer !== null) {
            exec('docker stop -t 1 ' . escapeshellarg($this->redisContainer) . ' >/dev/null 2>&1', result_code: $code);
            self::assertSame(0, $code, '停止同端点 Redis 容器失败');
        }
        $this->waitRedisStopped();
    }

    private function destroyRedisEndpoint(): void
    {
        if (is_resource($this->redisProcess)) {
            proc_terminate($this->redisProcess);
            proc_close($this->redisProcess);
            $this->redisProcess = null;
        }
        if ($this->redisContainer !== null) {
            exec('docker rm -f ' . escapeshellarg($this->redisContainer) . ' >/dev/null 2>&1');
            $this->redisContainer = null;
        }
    }

    private function waitRedisReady(): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            try {
                $probe = new \Redis();
                if ($probe->connect('127.0.0.1', $this->redisPort, 0.2) && $probe->ping() !== false) {
                    $probe->close();

                    return;
                }
            } catch (\Throwable) {
                // 等待同端点监听就绪
            }
            usleep(50_000);
        }
        self::fail('同端点 Redis 127.0.0.1:' . $this->redisPort . ' 未在预期时间内就绪');
    }

    private function waitRedisStopped(): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->redisPort, $errno, $errstr, 0.1);
            if (!is_resource($socket)) {
                return;
            }
            fclose($socket);
            usleep(50_000);
        }
        self::fail('同端点 Redis 127.0.0.1:' . $this->redisPort . ' 停止后仍处于监听状态');
    }

    private static function allocateLoopbackPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($server, '分配临时本地端口失败：' . $errstr);
        $name = stream_socket_get_name($server, false);
        fclose($server);
        self::assertIsString($name);
        $pos = strrpos($name, ':');
        self::assertNotFalse($pos);

        return (int) substr($name, $pos + 1);
    }

    private static function hasBinary(string $binary): bool
    {
        exec('command -v ' . escapeshellarg($binary) . ' >/dev/null 2>&1', result_code: $code);

        return $code === 0;
    }

    /** @return array{domain: string, schema_version: string, dataset_digest: string, release_version: string, max_entries: int, max_bytes: int} */
    private function allowEntry(): array
    {
        return [
            'domain' => 'dict',
            'schema_version' => 'v1',
            'dataset_digest' => CachePrewarmDataset::computeDatasetDigest([['business_key' => 'color:list', 'payload' => '{"colors":["red"]}']]),
            'release_version' => '1.1.0',
            'max_entries' => 100,
            'max_bytes' => 1024 * 1024,
        ];
    }

    /**
     * @return array{CacheAccess, PreparedCacheKey}
     */
    private function fixture(): array
    {
        self::assertNotNull($this->conn);
        $clock = function (): float {
            return $this->fakeNow;
        };
        $redis = new RedisCacheStore($this->redisCommand(0));
        $registry = LockRegistry::fromArray(['cache.rebuild:*' => ['backend' => 'redis']]);
        $rebuild = new RedisLeaseLock($registry, str_repeat('a', 32), $this->redisCommand(1), $clock);
        $circuit = new CacheCircuit($clock);
        $fallback = new FallbackCache(
            new DatabaseCacheStore($this->conn),
            new CacheBudget($clock, 2, 2, 1),
            new CacheCircuit($clock, 10, 2000, 1, 0, 3),
        );
        $access = new CacheAccess(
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
        $prepared = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:list');

        return [$access, $prepared];
    }

    private function lockRowCount(): int
    {
        self::assertNotNull($this->conn);
        $count = $this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_lock');
        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            self::fail('锁表 COUNT 查询返回了非整数值');
        }

        return (int) $count;
    }

    /** 只写数据行不写激活哨兵：模拟半批预热中断后的残局。 */
    private function seedPrewarmRows(PreparedCacheKey $prepared, string $payload): void
    {
        self::assertNotNull($this->conn);
        IntegrationSnowflakeFactory::ensureRuntime();
        $store = new DatabaseCacheStore($this->conn);
        $store->storeRows([[
            'id' => SnowflakeRuntime::next(),
            'digest' => $prepared->key()->digest(),
            'payload' => $payload,
            'ttl_seconds' => 1800,
        ]]);
    }

    /** 经维护进程真实预热缩集并写激活哨兵，不再手工拼可读残态。 */
    private function prewarmRows(PreparedCacheKey $prepared, string $payload): void
    {
        self::assertNotNull($this->conn);
        $allow = $this->allowEntry();
        $entries = [['business_key' => 'color:list', 'payload' => $payload]];
        $allow['dataset_digest'] = CachePrewarmDataset::computeDatasetDigest($entries);
        $dataset = self::trustedDataset([$allow], $allow);
        $probeStore = new RedisCacheStore($this->redisCommand(0));
        (new CacheMaintenanceWorker())->prewarm(
            $this->conn,
            new DatabaseLeaseLock(
                $this->conn,
                LockRegistry::fromArray(['host.cache.prewarm' => ['backend' => 'database']]),
                str_repeat('p', 32),
            ),
            $dataset,
            'deploy-test',
            'core',
            $entries,
            new class($probeStore) implements RedisHealthProbe {
                public function __construct(private readonly RedisCacheStore $store)
                {
                }

                public function isHealthy(): bool
                {
                    return $this->store->probe();
                }
            },
            1800,
        );
    }

    /**
     * 测试显式进入私有受信匹配路径，模拟编译配置加载后的白名单。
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

    public function testStopRecoveryAndHotKeyContention(): void
    {
        [$access, $prepared] = $this->fixture();
        $payload = '{"colors":["red"]}';
        $this->prewarmRows($prepared, $payload);

        // 健康期：loader 装配回填，命中后 Redis 层直返
        $loads = new class {
            public int $count = 0;
        };
        $loader = static function () use ($loads, $payload): string {
            $loads->count++;

            return $payload;
        };
        $lookup = $access->rememberPrepared($prepared, $loader);
        self::assertSame(CacheLookup::HIT, $lookup->status());
        self::assertSame(1, $loads->count);
        $lookup = $access->rememberPrepared($prepared, $loader);
        self::assertSame(1, $loads->count);
        self::assertSame('redis', $lookup->layer());

        // 热点争用：他人持重建锁时，争用者等 50ms 复查仍 miss 按 503 结束，不触源
        $hot = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:hot');
        $hotLockKey = 'sand:lock:' . hash('sha256', 'cache.rebuild:' . bin2hex($hot->key()->digest()));
        $this->redis(1)->set($hotLockKey, str_repeat('b', 32) . random_bytes(32));
        $loadsBefore = $loads->count;
        $lookup = $access->rememberPrepared($hot, $loader);
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame($loadsBefore, $loads->count, '争用失败不得触源');
        $this->redis(1)->del($hotLockKey);
        // 锁空出后同键重建只放一次回源
        $lookup = $access->rememberPrepared($hot, $loader);
        self::assertSame(CacheLookup::HIT, $lookup->status());
        self::assertSame($loadsBefore + 1, $loads->count);
        $loads->count = 1; // 归一化计数，后续断言只看增量

        // 停缓存实例：键空间隔离断言——锁键在 sand:lock: 前缀、缓存键在
        // sand:cache: 前缀，身份/会话存储键（redis_session_ 等）从不被本路径触达
        $cacheKeys = $this->redis(0)->keys('sand:cache:*');
        foreach ($cacheKeys as $key) {
            self::assertStringStartsWith('sand:cache:', $key);
            self::assertStringNotContainsString('session', $key);
        }
        // 在同一 Redis 端点上真实停止实例，不再改投其他端口
        $this->stopRedisEndpoint();

        // 故障窗口：白名单键走 DB 兜底命中，loader 零调用（源表零穿透）
        $locksBefore = $this->lockRowCount();
        $lookup = $access->rememberPrepared($prepared, $loader);
        self::assertSame(CacheLookup::HIT, $lookup->status());
        self::assertSame('database', $lookup->layer());
        self::assertSame(1, $loads->count);
        self::assertSame($locksBefore, $this->lockRowCount(), 'Redis 中断不得自动切用数据库锁');

        // 未预热的业务键：DB miss 也绝不回源，按不可用结束
        $cold = PreparedCacheKey::create($this->allowEntry(), 'deploy-test', 'core', 'color:cold');
        $lookup = $access->rememberPrepared($cold, $loader);
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame(1, $loads->count);

        // 半批预热只有数据行、没有激活哨兵：即使行未过期也不可读
        $halfAllow = $this->allowEntry();
        $halfAllow['release_version'] = '1.2.0-half';
        $halfAllow['dataset_digest'] = 'd-half';
        $half = PreparedCacheKey::create($halfAllow, 'deploy-test', 'core', 'color:half');
        $this->seedPrewarmRows($half, $payload);
        [$halfAccess] = $this->fixture();
        $lookup = $halfAccess->rememberPrepared($half, $loader);
        self::assertSame(CacheLookup::UNAVAILABLE, $lookup->status());
        self::assertSame(1, $loads->count);
        self::assertSame($locksBefore, $this->lockRowCount(), '半批预热读取也不得触碰数据库锁');

        // 限额：并发槽 1 + 突发 2 的预算在密集调用下耗尽即 limited
        $budgeted = 0;
        for ($i = 0; $i < 8; $i++) {
            $reply = $access->rememberPrepared($prepared, $loader);
            if ($reply->status() === CacheLookup::LIMITED) {
                $budgeted++;
            }
        }
        self::assertGreaterThan(0, $budgeted, '预算耗尽必须出现 limited');
        self::assertSame(1, $loads->count, '全程 loader 不得再次被调用');

        // 恢复：在同一 Redis 端点重新启动实例，熔断 open 期满后经半开探针关闭，链路回到 Redis 命中；
        // 回填只在重建锁持有者处发生，恢复窗口限速不放大穿透
        $this->startRedisEndpoint();
        $this->fakeNow += 6.0;
        $recovered = false;
        for ($probe = 0; $probe < 10 && !$recovered; $probe++) {
            $this->fakeNow += 2.1;
            $lookup = $access->rememberPrepared($prepared, $loader);
            if ($lookup->status() === CacheLookup::HIT && $lookup->layer() === 'redis') {
                $recovered = true;
            }
        }
        self::assertTrue($recovered, '恢复后必须回到 Redis 命中');
        self::assertLessThanOrEqual(2, $loads->count, '恢复重建回源次数有界');
    }
}
