<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Tests\Integration\Task;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Task\MappedTaskHandlerFactory;
use Sandadmin\Task\PdoTaskStore;
use Sandadmin\Task\SystemClock;
use Sandadmin\Task\TaskClaimPolicy;
use Sandadmin\Task\TaskConfig;
use Sandadmin\Task\TaskExecutor;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;
use Sandadmin\Task\TaskIdempotencyConflictException;
use Sandadmin\Task\TaskState;
use Sandadmin\Task\TaskStorageException;
use Sandadmin\Tests\Integration\Support\PgTaskCase;
use Sandadmin\Tests\Support\TaskRunFixture;

/**
 * PdoTaskStore 对 sand_system_task_run 基线表的读写与认领语义验证。
 * 需要 SAND_TEST_DB_URL 指向已应用 0001 基线迁移的 PostgreSQL 或 MySQL。
 */
#[Group('integration')]
final class TaskStorePgTest extends PgTaskCase
{
    public function testInsertAndFindRoundtrip(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(
            type: 'export.users',
            createdBy: self::$userId,
            payload: ['scope' => 'all', 'page' => 1],
        );
        $store->insert($task);

        $found = $store->findByPublicId($task->publicId);
        self::assertNotNull($found);
        self::assertSame('export.users', $found->type);
        self::assertSame(TaskState::Queued, $found->state);
        // json 列不保证保留键序，逐键断言而不是整体比对
        self::assertSame('all', $found->payload['scope'] ?? null);
        self::assertSame(1, $found->payload['page'] ?? null);
        self::assertSame(self::$userId, $found->createdBy);
    }

    public function testPublicIdIsUuidAndUnique(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $task->publicId
        );
        $this->expectException(TaskStorageException::class);
        $store->insert($task);
    }

    public function testIdempotencyKeyUniquePerType(): void
    {
        $store = self::store();
        $first = TaskRunFixture::make(type: 'noop', createdBy: self::$userId, idempotencyKey: 'dup-key');
        $store->insert($first);
        $second = TaskRunFixture::make(type: 'noop', createdBy: self::$userId, idempotencyKey: 'dup-key');
        try {
            $store->insert($second);
            self::fail('应抛出幂等冲突');
        } catch (TaskIdempotencyConflictException) {
        }
        // 不同类型同键允许
        $other = TaskRunFixture::make(type: 'other', createdBy: self::$userId, idempotencyKey: 'dup-key');
        $store->insert($other);
        self::assertNotNull($store->findByIdempotencyKey('noop', 'dup-key'));
        self::assertNotNull($store->findByIdempotencyKey('other', 'dup-key'));
    }


    public function testIdempotentDispatchDoesNotRepeatExternalSideEffect(): void
    {
        $dispatcher = self::dispatcher();
        $first = $dispatcher->dispatch('effect.integration', [], self::$userId, 'same-side-effect');
        $second = $dispatcher->dispatch('effect.integration', [], self::$userId, 'same-side-effect');
        self::assertSame($first->publicId, $second->publicId);

        $handler = new class implements TaskHandler {
            public int $count = 0;

            public function handle(TaskRun $task, TaskProgress $progress): ?array
            {
                $this->count++;

                return null;
            }
        };
        $executor = new TaskExecutor(
            self::store(),
            new MappedTaskHandlerFactory(['effect.integration' => $handler]),
            new SystemClock(),
            'idempotency-worker',
            TaskConfig::fromArray([]),
        );

        self::assertNotNull($executor->tick());
        self::assertNull($executor->tick());
        self::assertSame(1, $handler->count);
    }

    public function testClaimTransitionsToRunningWithLease(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));
        $policy = new TaskClaimPolicy(60, 3, [], 4);

        $claimed = $store->claimNext('worker-1', $now, $policy);
        self::assertNotNull($claimed);
        self::assertSame(TaskState::Running, $claimed->state);
        self::assertSame('worker-1', $claimed->lockedBy);
        self::assertSame(1, $claimed->attempt);
        self::assertNotNull($claimed->leaseExpireTime);
        self::assertNotNull($claimed->leaseToken);
        self::assertNotNull($claimed->startTime);

        // 租约未过期：第二个 worker 领不到
        $again = $store->claimNext('worker-2', $now->modify('+30 seconds'), $policy);
        self::assertNull($again);
    }

    public function testExpiredLeaseIsReclaimed(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));
        $policy = new TaskClaimPolicy(60, 3, [], 4);
        $first = $store->claimNext('worker-dead', $now, $policy);
        self::assertNotNull($first);

        $reclaimed = $store->claimNext('worker-live', $now->modify('+61 seconds'), $policy);
        self::assertNotNull($reclaimed);
        self::assertSame($task->publicId, $reclaimed->publicId);
        self::assertSame(2, $reclaimed->attempt);
        self::assertSame('worker-live', $reclaimed->lockedBy);
        self::assertNotNull($reclaimed->leaseToken);
        self::assertNotSame($first->leaseToken, $reclaimed->leaseToken);
    }


    public function testLegacyRunningRowWithoutLeaseIsReclaimedAfterUpgrade(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(type: 'limited.concurrent', createdBy: self::$userId);
        $store->insert($task);
        self::pdo()->exec(
            "UPDATE sand_system_task_run SET state = 'running', locked_by = 'old-worker',"
            . " lease_token = NULL, lease_expire_time = NULL WHERE public_id = '" . $task->publicId . "'"
        );
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));

        $claimed = $store->claimNext('worker-new', $now, new TaskClaimPolicy(60, 3, ['limited.concurrent' => 1], 4));

        self::assertNotNull($claimed);
        self::assertSame($task->publicId, $claimed->publicId);
        self::assertSame('worker-new', $claimed->lockedBy);
        self::assertNotNull($claimed->leaseToken);
        self::assertNotNull($claimed->leaseExpireTime);
    }

    public function testMaxAttemptsMarksFailed(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));
        $policy = new TaskClaimPolicy(60, 1, [], 4);
        $claimed = $store->claimNext('w1', $now, $policy);
        self::assertNotNull($claimed);
        self::assertSame(1, $claimed->attempt);

        $next = $store->claimNext('w2', $now->modify('+61 seconds'), $policy);
        self::assertNull($next);
        $after = $store->findByPublicId($task->publicId);
        self::assertSame(TaskState::Failed, $after?->state);
        self::assertSame('max_attempts_exceeded', $after->errorCode);
        self::assertNotNull($after->finishTime);
        self::assertNotNull($after->deadLetterTime);
    }

    public function testDelayedTaskIsNotClaimedBeforeAvailableTime(): void
    {
        $store = self::store();
        $available = new \DateTimeImmutable('2026-11-10 12:01:00+00:00');
        $store->insert(TaskRunFixture::make(
            createdBy: self::$userId,
            availableTime: $available,
        ));
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 3, [], 4);

        self::assertNull($store->claimNext('w1', $now, $policy));
        $claimed = $store->claimNext('w1', $now->modify('+61 seconds'), $policy);
        self::assertNotNull($claimed);
        self::assertArrayNotHasKey('__queue', $claimed->payload);
    }

    public function testDeferredTasksDoNotStarveReadyTasks(): void
    {
        // 回归：超过 100 个未到点延迟任务排在前面时，到点任务仍必须被认领。
        $store = self::store();
        $future = new \DateTimeImmutable('2026-11-10 13:00:00+00:00');
        for ($index = 0; $index < 105; $index++) {
            $store->insert(TaskRunFixture::make(
                createdBy: self::$userId,
                availableTime: $future,
                createTime: new \DateTimeImmutable('2026-11-10 10:00:00+00:00'),
            ));
        }
        $ready = TaskRunFixture::make(
            createdBy: self::$userId,
            type: 'ready.type',
            createTime: new \DateTimeImmutable('2026-11-10 10:30:00+00:00'),
        );
        $store->insert($ready);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 3, [], 4);

        $claimed = $store->claimNext('w1', $now, $policy);

        self::assertNotNull($claimed);
        self::assertSame('ready.type', $claimed->type);
    }

    public function testDeadReplayResetsAttemptAndQueueMetadata(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 1, [], 4);
        self::assertNotNull($store->claimNext('w1', $now, $policy));
        self::assertNull($store->claimNext('w2', $now->modify('+61 seconds'), $policy));

        self::assertSame(1, $store->searchDead(1, 10)->total);
        self::assertTrue($store->replayDead($task->publicId, $now));
        $replayed = $store->findByPublicId($task->publicId);
        self::assertSame(TaskState::Queued, $replayed?->state);
        self::assertSame(0, $replayed->attempt);
        self::assertNull($replayed->deadLetterTime);
        self::assertSame(0, $store->searchDead(1, 10)->total);
    }

    public function testMalformedIdDoesNotAbortBatchReplay(): void
    {
        // 回归：批量重放里混入畸形编号时，后面的合法编号仍必须重放成功。
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 1, [], 4);
        self::assertNotNull($store->claimNext('w1', $now, $policy));
        self::assertNull($store->claimNext('w2', $now->modify('+61 seconds'), $policy));
        self::assertSame(1, $store->searchDead(1, 10)->total);

        $count = $store->replayDeadMany(['not-a-uuid', $task->publicId, $task->publicId], $now);

        self::assertSame(1, $count);
        self::assertSame(TaskState::Queued, $store->findByPublicId($task->publicId)?->state);
    }

    public function testConcurrencyLimitPerType(): void
    {
        $store = self::store();
        $store->insert(TaskRunFixture::make(type: 'limited', createdBy: self::$userId));
        $store->insert(TaskRunFixture::make(type: 'limited', createdBy: self::$userId));
        $store->insert(TaskRunFixture::make(type: 'free', createdBy: self::$userId));
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));
        $policy = new TaskClaimPolicy(60, 3, ['limited' => 1], 4);

        $first = $store->claimNext('w1', $now, $policy);
        self::assertNotNull($first);
        // limited 已达上限 1，但 free 类型仍可领
        $second = $store->claimNext('w2', $now, $policy);
        self::assertNotNull($second);
        self::assertSame('free', $second->type);
        $third = $store->claimNext('w3', $now, $policy);
        self::assertNull($third);
    }

    public function testProgressHeartbeatAndTerminalGuards(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00', new \DateTimeZone('UTC'));
        $policy = new TaskClaimPolicy(60, 3, [], 4);
        $claimed = $store->claimNext('w1', $now, $policy);
        self::assertNotNull($claimed);

        // 其他 worker 不能回写
        try {
            $store->reportProgress($task->publicId, 'wrong-token', 'x', 10, $now, 60);
            self::fail('应拒绝非持有者回写');
        } catch (TaskStorageException) {
        }

        $store->reportProgress($task->publicId, self::leaseToken($claimed), '导出中', 60, $now->modify('+10 seconds'), 60);
        $running = $store->findByPublicId($task->publicId);
        self::assertSame(60, $running?->progress);
        self::assertSame('导出中', $running->stage);

        $store->markSucceeded($task->publicId, self::leaseToken($claimed), ['file_id' => 3], $now->modify('+20 seconds'));
        $done = $store->findByPublicId($task->publicId);
        self::assertSame(TaskState::Succeeded, $done?->state);
        self::assertSame(100, $done->progress);
        self::assertSame(['file_id' => 3], $done->result);
        self::assertNull($done->leaseExpireTime);
        self::assertNotNull($done->finishTime);

        // 终态后无法再被认领或回写
        self::assertNull($store->claimNext('w9', $now->modify('+3600 seconds'), $policy));
        $this->expectException(TaskStorageException::class);
        $store->markFailed($task->publicId, self::leaseToken($claimed), 'x', 'y', $now);
    }


    public function testConcurrentClaimsCannotBreakSameTypeQuota(): void
    {
        $store = self::store();
        $store->insert(TaskRunFixture::make(type: 'limited.concurrent', createdBy: self::$userId));
        $store->insert(TaskRunFixture::make(type: 'limited.concurrent', createdBy: self::$userId));
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $directory = sys_get_temp_dir() . '/task-claim-race-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700, true));
        $scriptPath = $directory . '/claim.php';
        $startPath = $directory . '/start';
        $serverDir = dirname(__DIR__, 3);
        $script = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[1] . '/vendor/autoload.php';

$start = $argv[2];
$worker = $argv[3];
$url = stream_get_contents(STDIN);
if (!is_string($url) || $url === '') {
    fwrite(STDERR, 'missing database url on stdin');
    exit(3);
}
$deadline = microtime(true) + 5;
while (!is_file($start) && microtime(true) < $deadline) {
    usleep(1000);
}
$config = Sandadmin\Infra\Db\DatabaseConfig::normalize(['url' => $url]);
$pdo = new PDO(
    Sandadmin\Infra\Db\DatabaseConfig::buildPdoDsn($config),
    $config['user'],
    $config['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
);
$store = new Sandadmin\Task\PdoTaskStore($pdo);
$claimed = $store->claimNext(
    $worker,
    new DateTimeImmutable('2026-11-10 12:00:00+00:00'),
    new Sandadmin\Task\TaskClaimPolicy(60, 3, ['limited.concurrent' => 1], 4),
);
echo json_encode($claimed === null ? null : [
    'public_id' => $claimed->publicId,
    'type' => $claimed->type,
    'locked_by' => $claimed->lockedBy,
], JSON_THROW_ON_ERROR);
PHP;
        self::assertNotFalse(file_put_contents($scriptPath, $script));
        $processes = [];
        $pipes = [];
        foreach (['worker-a', 'worker-b'] as $worker) {
            $pipe = [];
            $process = proc_open(
                [PHP_BINARY, $scriptPath, $serverDir, $startPath, $worker],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipe,
            );
            self::assertIsResource($process);
            // 测试库 URL 含密码时不能暴露在进程命令行；stdin 只在父子进程之间传递。
            $written = fwrite($pipe[0], $url);
            fclose($pipe[0]);
            self::assertSame(strlen($url), $written);
            $processes[$worker] = $process;
            $pipes[$worker] = $pipe;
        }
        usleep(100000);
        self::assertNotFalse(touch($startPath));

        $outputs = [];
        foreach ($processes as $worker => $process) {
            $stdout = stream_get_contents($pipes[$worker][1]);
            $stderr = stream_get_contents($pipes[$worker][2]);
            fclose($pipes[$worker][1]);
            fclose($pipes[$worker][2]);
            $exitCode = proc_close($process);
            self::assertSame(0, $exitCode, '并发认领子进程失败: ' . (is_string($stderr) ? $stderr : ''));
            self::assertIsString($stdout);
            $decoded = json_decode($stdout, true);
            self::assertTrue($decoded === null || is_array($decoded), '子进程输出不是 JSON: ' . $stdout);
            $outputs[$worker] = $decoded;
        }

        $claimed = array_values(array_filter($outputs, static fn (mixed $row): bool => is_array($row)));
        self::assertCount(1, $claimed, '两个并发 worker 最多只能有一个突破同类型上限前的认领成功');
        $firstClaim = $claimed[0] ?? null;
        self::assertIsArray($firstClaim);
        self::assertSame('limited.concurrent', $firstClaim['type']);
    }

    public function testOldLeaseTokenCannotWriteAfterExpiredTakeover(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 3, [], 4);
        $first = $store->claimNext('worker-old', $now, $policy);
        self::assertNotNull($first);
        $secondPdo = self::freshConnection();
        self::assertInstanceOf(\PDO::class, $secondPdo);
        $secondStore = new PdoTaskStore($secondPdo);
        $second = $secondStore->claimNext('worker-new', $now->modify('+61 seconds'), $policy);
        self::assertNotNull($second);

        try {
            $store->reportProgress($task->publicId, self::leaseToken($first), '导出中', 50, $now->modify('+62 seconds'), 60);
            self::fail('旧租约令牌不得晚到回写');
        } catch (TaskStorageException) {
        }

        $secondStore->reportProgress($task->publicId, self::leaseToken($second), '导出中', 50, $now->modify('+62 seconds'), 60);
        self::assertSame(50, $store->findByPublicId($task->publicId)?->progress);
    }

    public function testExpiredLeaseTokenCannotWriteWithoutTakeover(): void
    {
        $store = self::store();
        $task = TaskRunFixture::make(createdBy: self::$userId);
        $store->insert($task);
        $now = new \DateTimeImmutable('2026-11-10 12:00:00+00:00');
        $policy = new TaskClaimPolicy(60, 3, [], 4);
        $claimed = $store->claimNext('worker-expired', $now, $policy);
        self::assertNotNull($claimed);

        $this->expectException(TaskStorageException::class);
        $store->markSucceeded($task->publicId, self::leaseToken($claimed), null, $now->modify('+61 seconds'));
    }

    private static function leaseToken(\Sandadmin\Task\TaskRun $task): string
    {
        self::assertNotNull($task->leaseToken);

        return $task->leaseToken;
    }

    public function testSearchFiltersAndPaginates(): void
    {
        $store = self::store();
        for ($i = 0; $i < 5; $i++) {
            $store->insert(TaskRunFixture::make(
                type: $i % 2 === 0 ? 'alpha' : 'beta',
                createdBy: $i < 3 ? self::$userId : self::$otherUserId,
            ));
        }
        $own = $store->search(self::$userId, null, null, 1, 20);
        self::assertSame(3, $own->total);
        $byType = $store->search(null, 'alpha', null, 1, 20);
        self::assertSame(3, $byType->total);
        $page = $store->search(null, null, null, 2, 2);
        self::assertSame(5, $page->total);
        self::assertCount(2, $page->items);
        self::assertSame(2, $page->page);
    }
}
