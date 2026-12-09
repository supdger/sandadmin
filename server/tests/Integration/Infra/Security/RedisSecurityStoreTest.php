<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Security;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Resilience\CircuitPermit;
use Sandadmin\Domain\Resilience\CircuitPolicy;
use Sandadmin\Domain\Resilience\CircuitState;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Infra\Resilience\RedisCircuitBackend;
use Sandadmin\Infra\Security\RedisGuardStore;

/** 真实 Redis 验证：并发原子递增、半开许可并发抢占、超时释放名额与同代迟到失败入账。 */
#[Group('redis')]
final class RedisSecurityStoreTest extends TestCase
{
    public function testConcurrentGuardFailuresNeverLoseIncrements(): void
    {
        $redis = self::redis();
        if (!$redis instanceof \Redis) {
            self::fail('需要 SAND_TEST_REDIS_URL 指向真实 Redis');
        }
        $prefix = 'test:guard:' . bin2hex(random_bytes(6)) . ':';
        $subject = hash('sha256', 'login-guard|account|redis-integration');
        $key = $prefix . hash('sha256', 'account|' . $subject);
        $autoload = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);
        $code = 'require ' . $autoload . ';'
            . '$redis=new \\Redis();$redis->connect(' . var_export(self::host(), true) . ',' . self::port() . ');$redis->select(' . self::database() . ');'
            . '$store=new \\Sandadmin\\Infra\\Security\\RedisGuardStore(static function(string $command,array $args) use ($redis): mixed {'
            . 'if ($command===\'EVAL\') { return $redis->rawCommand(\'EVAL\',$args[0],1,$args[2],$args[3]); }'
            . 'if ($command===\'GET\') { return $redis->get($args[0]); }'
            . 'if ($command===\'DEL\') { return $redis->del($args[0]); }'
            . 'throw new \\RuntimeException(\'unexpected command\');'
            . '},' . var_export($prefix, true) . ');'
            . '$policy=new \\Sandadmin\\Domain\\Security\\GuardPolicy(100,200,10,40,100,3600);'
            . '$now=time();for($i=0;$i<5;$i++){$store->recordFailure(\'account\',' . var_export($subject, true) . ',$policy,false,$now,$now+3600);}';
        try {
            self::runWorkers($code, 6);
            $store = self::guardStore($redis, $prefix);
            $state = $store->load('account', $subject);

            self::assertSame(30, $state->failures);
        } finally {
            $redis->del($key);
            $redis->close();
        }
    }


    public function testConcurrentSlidingWindowNeverExceedsLimit(): void
    {
        $redis = self::redis();
        if (!$redis instanceof \Redis) {
            self::fail('需要 SAND_TEST_REDIS_URL 指向真实 Redis');
        }
        $prefix = 'test:rate:' . bin2hex(random_bytes(6)) . ':';
        $subject = 'login|ip|redis-integration';
        $key = $prefix . hash('sha256', $subject);
        $template = <<<'PHP'
require '__AUTOLOAD__';
$redis = new \Redis();
$redis->connect('__HOST__', __PORT__);
$redis->select(__DATABASE__);
$backend = new \Sandadmin\Infra\Security\RedisRateBackend(
    static function (string $script, string $key, string $payload) use ($redis): mixed {
        return $redis->rawCommand('EVAL', $script, 1, $key, $payload);
    },
    '__PREFIX__',
);
$rule = new \Sandadmin\Domain\Security\RateRule(
    'login',
    \Sandadmin\Domain\Security\RateDimension::Ip,
    \Sandadmin\Domain\Security\RateAlgorithm::SlidingWindow,
    10,
    60,
);
$allowed = 0;
for ($index = 0; $index < 5; $index++) {
    if ($backend->consume('__SUBJECT__', $rule)->allowed) {
        $allowed++;
    }
}
echo (string) $allowed;
PHP;
        $code = str_replace(
            ['__AUTOLOAD__', '__HOST__', '__PORT__', '__DATABASE__', '__PREFIX__', '__SUBJECT__'],
            [dirname(__DIR__, 4) . '/vendor/autoload.php', self::host(), (string) self::port(), (string) self::database(), $prefix, $subject],
            $template,
        );
        try {
            $answers = self::runWorkers($code, 6);

            self::assertSame(10, array_sum(array_map('intval', $answers)), '6 个并发 worker 共 30 次消费最多只能放行 10 次');
        } finally {
            $redis->del($key);
            $redis->del($key . ':seq');
            $redis->close();
        }
    }

    public function testConcurrentProbePermitsExpireAndSameGenerationFailuresStillCount(): void
    {
        $redis = self::redis();
        if (!$redis instanceof \Redis) {
            self::fail('需要 SAND_TEST_REDIS_URL 指向真实 Redis');
        }
        $prefix = 'test:circuit:' . bin2hex(random_bytes(6)) . ':';
        $name = 'downstream-' . bin2hex(random_bytes(5));
        $key = $prefix . hash('sha256', $name);
        $policy = new CircuitPolicy(50, 50, 100, 2, 10, 250, 2, 400);
        $backend = self::circuitBackend($redis, $prefix);
        try {
            $firstGate = $backend->acquire($name, $policy);
            self::assertInstanceOf(CircuitPermit::class, $firstGate->permit);
            $backend->complete($name, $policy, false, 20, $firstGate->permit);
            // 闭合态许可同样只能核销一次：重放不得重复写入滚动窗口。
            $backend->complete($name, $policy, false, 20, $firstGate->permit);
            self::assertSame(1, $backend->snapshot($name, $policy)->totalCalls);
            $secondGate = $backend->acquire($name, $policy);
            self::assertInstanceOf(CircuitPermit::class, $secondGate->permit);
            $backend->complete($name, $policy, false, 20, $secondGate->permit);
            self::assertSame(CircuitState::Open, $backend->snapshot($name, $policy)->state);
            usleep(280000);

            $autoload = var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true);
            $code = 'require ' . $autoload . ';'
                . '$redis=new \\Redis();$redis->connect(' . var_export(self::host(), true) . ',' . self::port() . ');$redis->select(' . self::database() . ');'
                . '$backend=new \\Sandadmin\\Infra\\Resilience\\RedisCircuitBackend(static function(string $script,string $key,string $payload) use ($redis): mixed {'
                . 'return $redis->rawCommand(\'EVAL\',$script,1,$key,$payload);'
                . '},' . var_export($prefix, true) . ');'
                . '$policy=new \\Sandadmin\\Domain\\Resilience\\CircuitPolicy(50,50,100,2,10,250,2,400);'
                . '$gate=$backend->acquire(' . var_export($name, true) . ',$policy);'
                . 'echo ($gate->allowed && $gate->probe) ? \'1:\'.$gate->permit->id.\':\'.$gate->permit->generation.\':\'.$gate->permit->expiresAtMs : \'0\';';
            $answers = self::runWorkers($code, 6);
            self::assertSame(2, count(array_filter($answers, static fn (string $answer): bool => str_starts_with($answer, '1:'))));
            $winner = null;
            foreach ($answers as $answer) {
                if (str_starts_with($answer, '1:')) {
                    $winner = explode(':', $answer);
                    break;
                }
            }
            self::assertIsArray($winner);

            $first = $backend->acquire($name, $policy);
            self::assertFalse($first->allowed, '两个并发许可占满后必须拒绝额外探测');
            usleep(430000);
            $freshOne = $backend->acquire($name, $policy);
            $freshTwo = $backend->acquire($name, $policy);
            self::assertTrue($freshOne->allowed);
            self::assertTrue($freshTwo->allowed);
            self::assertInstanceOf(CircuitPermit::class, $freshOne->permit);
            self::assertInstanceOf(CircuitPermit::class, $freshTwo->permit);

            $closingOne = $backend->complete($name, $policy, true, 20, $freshOne->permit);
            self::assertSame(CircuitState::HalfOpen, $closingOne->state);
            $closingTwo = $backend->complete($name, $policy, true, 20, $freshTwo->permit);
            self::assertSame(CircuitState::Closed, $closingTwo->state);

            $stale = new CircuitPermit((string) $winner[1], (int) $winner[2], (int) $winner[3], true);
            $afterStale = $backend->complete($name, $policy, false, 20, $stale);
            self::assertSame(CircuitState::Open, $afterStale->state, '关闭也不能丢弃同代已在下游飞行的探测失败');
            $duplicate = $backend->complete($name, $policy, false, 20, $stale);
            self::assertSame(CircuitState::Open, $duplicate->state, '同一迟到许可不能重复推进状态');
            self::assertSame(0, $backend->snapshot($name, $policy)->totalCalls, '半开失败不写闭合态滚动窗口');
        } finally {
            $redis->del($key);
            $redis->close();
        }
    }

    private static function guardStore(\Redis $redis, string $prefix): RedisGuardStore
    {
        return new RedisGuardStore(static function (string $command, array $args) use ($redis): mixed {
            if ($command === 'EVAL') {
                return $redis->rawCommand('EVAL', $args[0], 1, $args[2], $args[3]);
            }
            if ($command === 'GET') {
                return $redis->get($args[0]);
            }
            if ($command === 'DEL') {
                return $redis->del($args[0]);
            }

            throw new \RuntimeException('unexpected command');
        }, $prefix);
    }

    private static function circuitBackend(\Redis $redis, string $prefix): RedisCircuitBackend
    {
        return new RedisCircuitBackend(static function (string $script, string $key, string $payload) use ($redis): mixed {
            return $redis->rawCommand('EVAL', $script, 1, $key, $payload);
        }, $prefix);
    }

    /** @return list<string> */
    private static function runWorkers(string $code, int $workers): array
    {
        $processes = [];
        for ($index = 0; $index < $workers; $index++) {
            $process = proc_open(
                PHP_BINARY . ' -r ' . escapeshellarg($code),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $answers = [];
        foreach ($processes as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            self::assertSame(0, $status, is_string($error) ? $error : 'worker failed');
            $answers[] = is_string($out) ? trim($out) : '';
        }

        return $answers;
    }

    private static function redis(): ?\Redis
    {
        $url = getenv('SAND_TEST_REDIS_URL');
        if (!is_string($url) || $url === '') {
            return null;
        }
        $redis = new \Redis();
        try {
            if (!$redis->connect(self::host(), self::port(), 1.0)) {
                return null;
            }
            $database = self::database();
            if ($database > 0) {
                $redis->select($database);
            }

            return $redis;
        } catch (\RedisException) {
            return null;
        }
    }

    private static function host(): string
    {
        $host = parse_url((string) getenv('SAND_TEST_REDIS_URL'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    private static function port(): int
    {
        $port = parse_url((string) getenv('SAND_TEST_REDIS_URL'), PHP_URL_PORT);

        return is_int($port) ? $port : 6379;
    }

    private static function database(): int
    {
        $path = parse_url((string) getenv('SAND_TEST_REDIS_URL'), PHP_URL_PATH);

        return is_string($path) && trim($path, '/') !== '' ? max(0, (int) trim($path, '/')) : 0;
    }
}
