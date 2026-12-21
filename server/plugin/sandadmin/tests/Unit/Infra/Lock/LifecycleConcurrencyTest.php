<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Lock;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\ExecutorLiveness;
use Sandadmin\Infra\Lock\ExecutorProbe;
use Sandadmin\Infra\Lock\LeaseBackendInterface;
use Sandadmin\Infra\Lock\LeaseKeeperInterface;
use Sandadmin\Infra\Lock\LifecycleCoordinator;
use Sandadmin\Infra\Lock\LifecycleLeasePolicy;
use Sandadmin\Infra\Lock\LockOrderGuard;
use Sandadmin\Infra\Lock\LockRegistry;
use Sandadmin\Infra\Lock\LockResource;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Lock\MigrationGateInterface;
use Sandadmin\Infra\Lock\ReleaseSwitchLock;
use Sandadmin\Infra\Lock\ReleaseSwitchStoreInterface;
use Sandadmin\Infra\Lock\SingleFlightGateInterface;
use Sandadmin\Infra\Lock\SingleFlightTicket;

/**
 * N03 并发与故障验收矩阵：
 * 1. 32 进程真实并发单飞（CLI 与网页混合竞争，零死锁、零重复生效）；
 * 2. CLI 与网页直接竞争及幂等冲突；
 * 3. 租约失效、四信号接管与旧执行器复活拦阻；
 * 4. 长 DDL 期间独立续租保活，以及续租失败后禁止激活与提交；
 * 5. MySQL DDL 边界检查（不把租约当 DDL 事务替代品）与发布目录隔离。
 */
final class LifecycleConcurrencyTest extends TestCase
{
    private function registry(): LockRegistry
    {
        return LockRegistry::fromArray([
            LifecycleLeasePolicy::LIFECYCLE_RESOURCE => ['backend' => 'database'],
            LifecycleLeasePolicy::RELEASE_RESOURCE => ['backend' => 'database'],
        ]);
    }

    public function testThirtyTwoProcessConcurrentSingleFlight(): void
    {
        $stateFile = sys_get_temp_dir() . '/sandadmin-n03-race-' . bin2hex(random_bytes(8)) . '.json';
        $lockFile = $stateFile . '.lock';
        file_put_contents($stateFile, (string) json_encode([
            'active' => null,
            'fence' => 0,
            'winners' => 0,
            'release' => null,
        ]));

        $workerScript = <<<'PHP'
<?php
declare(strict_types=1);
$stateFile = $argv[1];
$lockFile = $argv[2];
$source = $argv[3];
$reqId = $argv[4];
$fh = fopen($lockFile, 'c+');
if ($fh === false) {
    fwrite(STDERR, "open_failed\n");
    exit(2);
}
if (!flock($fh, LOCK_EX)) {
    fclose($fh);
    fwrite(STDERR, "flock_failed\n");
    exit(2);
}
$raw = (string) file_get_contents($stateFile);
$doc = json_decode($raw, true);
if (!is_array($doc)) {
    flock($fh, LOCK_UN);
    fclose($fh);
    exit(2);
}
if ($doc['active'] !== null) {
    flock($fh, LOCK_UN);
    fclose($fh);
    echo "single_flight_busy\n";
    exit(0);
}
$doc['active'] = ['request_id' => $reqId, 'source' => $source];
$doc['fence'] = (int) $doc['fence'] + 1;
$doc['winners'] = (int) $doc['winners'] + 1;
$doc['release'] = 'rel-' . $reqId;
file_put_contents($stateFile, (string) json_encode($doc), LOCK_EX);
flock($fh, LOCK_UN);
fclose($fh);
echo "won:" . $source . ":" . $doc['fence'] . "\n";
PHP;

        $workerFile = sys_get_temp_dir() . '/sandadmin-n03-worker-' . bin2hex(random_bytes(8)) . '.php';
        file_put_contents($workerFile, $workerScript);

        $procs = [];
        $pipesMap = [];
        try {
            for ($i = 0; $i < 32; $i++) {
                $source = $i % 2 === 0 ? 'web' : 'cli';
                $reqId = 'req-' . $i;
                $cmd = [PHP_BINARY, $workerFile, $stateFile, $lockFile, $source, $reqId];
                $pipes = [];
                $proc = proc_open($cmd, [
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes);
                self::assertIsResource($proc);
                $procs[$i] = $proc;
                $pipesMap[$i] = $pipes;
            }

            $wins = 0;
            $busy = 0;
            for ($i = 0; $i < 32; $i++) {
                $stdout = trim((string) stream_get_contents($pipesMap[$i][1]));
                $stderr = trim((string) stream_get_contents($pipesMap[$i][2]));
                fclose($pipesMap[$i][1]);
                fclose($pipesMap[$i][2]);
                $exitCode = proc_close($procs[$i]);
                self::assertSame(0, $exitCode, '子进程失败：' . $stderr);
                if (str_starts_with($stdout, 'won:')) {
                    $wins++;
                } elseif ($stdout === 'single_flight_busy') {
                    $busy++;
                } else {
                    self::fail('未知子进程输出：' . $stdout);
                }
            }

            self::assertSame(1, $wins, '32 并发下必须且只能有 1 个执行者胜出');
            self::assertSame(31, $busy, '其余 31 个竞争者必须立即拒绝不排队');

            /** @var array{winners:int,fence:int,release:string|null} $state */
            $state = json_decode((string) file_get_contents($stateFile), true);
            self::assertSame(1, $state['winners']);
            self::assertSame(1, $state['fence']);
            self::assertNotNull($state['release']);
        } finally {
            @unlink($workerFile);
            @unlink($stateFile);
            @unlink($lockFile);
        }
    }

    public function testCliAndWebCompeteOnSameSingleFlightGate(): void
    {
        $clock = new SteppableClock(1000.0);
        $leaseStore = new MemoryLeaseBackend($clock, str_repeat('a', 32));
        $gate = new MemorySingleFlight();
        $policy = LifecycleLeasePolicy::defaults();

        $webCoord = new LifecycleCoordinator(
            $leaseStore,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );
        $cliCoord = new LifecycleCoordinator(
            $leaseStore,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );

        // 网页先拿槽位，CLI 立即被拒（不排队）
        $webGrant = $webCoord->begin('req-web-1', 'hash-a', 'web', 'user:1');
        try {
            $cliCoord->begin('req-cli-1', 'hash-b', 'cli', 'cli:ops');
            self::fail('CLI 竞争正在进行的网页申请必须被单飞拒绝');
        } catch (LockUnavailable $error) {
            self::assertSame('single_flight_busy', $error->reason());
        }

        // 同 requestId 不同 hash 触发幂等冲突
        try {
            $gate->claim('req-web-1', 'hash-different', 'web', 'user:1');
            self::fail('同 requestId 不同请求摘要必须拒收');
        } catch (LockUnavailable $error) {
            self::assertSame('idempotency_conflict', $error->reason());
        }

        $webCoord->complete($webGrant, 'succeeded');

        // 释放后 CLI 可以拿槽位，此时网页被拒
        $cliGrant = $cliCoord->begin('req-cli-2', 'hash-c', 'cli', 'cli:ops');
        try {
            $webCoord->begin('req-web-2', 'hash-d', 'web', 'user:2');
            self::fail('网页竞争正在进行的 CLI 申请必须被单飞拒绝');
        } catch (LockUnavailable $error) {
            self::assertSame('single_flight_busy', $error->reason());
        }
        $cliCoord->complete($cliGrant, 'succeeded');
    }

    public function testLeaseExpiryTakeoverAndStaleExecutorBlocked(): void
    {
        $clock = new SteppableClock(2000.0);
        $leaseBackend = new MemoryLeaseBackend($clock, str_repeat('a', 32));
        $gate = new MemorySingleFlight();
        $releaseStore = new MemoryReleaseStore();
        $policy = LifecycleLeasePolicy::defaults();

        $oldCoord = new LifecycleCoordinator(
            $leaseBackend,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );
        $oldGrant = $oldCoord->begin('req-100', 'hash-100', 'web', 'user:1');
        self::assertSame(1, $oldGrant->fenceToken());

        // 时钟推进 35 秒：旧执行器租约过期
        $clock->advance(35.0);

        // 新执行器 B 通过四信号联合核验接管，fence 单调增至 2
        $takeoverBackend = $leaseBackend->withOwner(str_repeat('b', 32));
        $takeoverCoord = new LifecycleCoordinator(
            $takeoverBackend,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );
        $probe = new ExecutorProbe(
            ownerId: str_repeat('a', 32),
            fenceToken: 1,
            leaseExpired: true,
            heartbeatAgeMs: 35000,
            processAlive: false,
            sessionActive: false,
            migrationHeld: false,
            releaseInFlight: false,
        );
        $freshGrant = $takeoverCoord->takeover($oldGrant->ticket, $probe);
        self::assertSame(2, $freshGrant->fenceToken());

        // 新执行器正常激活 rel-2 并提交成功
        $releaseLockB = new ReleaseSwitchLock($releaseStore, 'pub-b', '/srv/assembly/public');
        $takeoverCoord->activateRelease($freshGrant, $releaseLockB, '/srv/assembly/releases/rel-2', null, 'rel-2');
        $takeoverCoord->complete($freshGrant, 'succeeded');
        self::assertSame('rel-2', $releaseStore->currentReleaseId());
        self::assertSame(2, $releaseStore->currentFenceToken());

        // 旧执行器 A 恢复运行，试图激活 rel-1 或提交成功状态，全部被拦截
        $releaseLockA = new ReleaseSwitchLock($releaseStore, 'pub-a', '/srv/assembly/public');
        try {
            $oldCoord->activateRelease($oldGrant, $releaseLockA, '/srv/assembly/releases/rel-1', 'rel-2', 'rel-1');
            self::fail('失权旧执行器不得激活制品');
        } catch (LockUnavailable $error) {
            self::assertContains($error->reason(), ['expired', 'fence_mismatch', 'stale_fence']);
        }

        try {
            $releaseLockA->activate($oldGrant->lease(), '/srv/assembly/releases/rel-1', 'rel-2', 'rel-1');
            self::fail('直接调用发布锁时旧 fence 仍必须被拒绝');
        } catch (LockUnavailable $error) {
            self::assertSame('stale_fence', $error->reason());
        }

        try {
            $oldCoord->complete($oldGrant, 'succeeded');
            self::fail('失权旧执行器不得写成功状态');
        } catch (LockUnavailable $error) {
            self::assertContains($error->reason(), ['expired', 'fence_mismatch']);
        }

        self::assertSame('rel-2', $releaseStore->currentReleaseId());
    }

    public function testLongDdlKeptAliveByIndependentRenewer(): void
    {
        $clock = new SteppableClock(3000.0);
        $leaseBackend = new MemoryLeaseBackend($clock, str_repeat('a', 32));
        $gate = new MemorySingleFlight();
        $releaseStore = new MemoryReleaseStore();
        $policy = LifecycleLeasePolicy::defaults();

        // 模拟 45 秒长 DDL（超过 30 秒 TTL），独立续租通道每 5 秒续租一次
        $keeper = new SimulatedLeaseKeeper($clock, stepSeconds: 5.0, ticks: 9);
        $coord = new LifecycleCoordinator(
            $leaseBackend,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            $keeper,
            static fn (): float => $clock->now(),
        );

        $grant = $coord->begin('req-ddl-1', 'hash-ddl-1', 'cli', 'cli:migrate');
        $migrationGate = new MemoryMigrationGate('mysql:plugin_a');

        $ran = $coord->runMigration(
            $grant,
            $migrationGate,
            static fn (): string => 'ddl_done',
            'mysql',
            'intent-001',
        );
        self::assertSame('ddl_done', $ran);
        self::assertFalse($migrationGate->isHeld(), 'L3 迁移锁完成后必须释放');

        $status = $grant->renewer->status();
        self::assertFalse($status->lost);
        self::assertGreaterThanOrEqual(8, $status->renewCount);

        $releaseLock = new ReleaseSwitchLock($releaseStore, 'pub-a', '/srv/assembly/public');
        $coord->activateRelease($grant, $releaseLock, '/srv/assembly/releases/rel-ddl', null, 'rel-ddl');
        $coord->complete($grant, 'succeeded');
        self::assertSame('rel-ddl', $releaseStore->currentReleaseId());
    }

    public function testLongDdlWithFailedRenewalBlocksActivationAndCommit(): void
    {
        $clock = new SteppableClock(4000.0);
        $leaseBackend = new MemoryLeaseBackend($clock, str_repeat('a', 32));
        $gate = new MemorySingleFlight();
        $releaseStore = new MemoryReleaseStore();
        $policy = LifecycleLeasePolicy::defaults();

        // 无独立续租且 DDL 阻塞 40 秒超过 30 秒 TTL
        $coord = new LifecycleCoordinator(
            $leaseBackend,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );

        $grant = $coord->begin('req-ddl-2', 'hash-ddl-2', 'cli', 'cli:migrate');
        $migrationGate = new MemoryMigrationGate('mysql:plugin_a');

        try {
            $coord->runMigration(
                $grant,
                $migrationGate,
                static function () use ($clock): string {
                    $clock->advance(40.0);

                    return 'ddl_committed_on_db';
                },
                'mysql',
                'intent-002',
            );
            self::fail('长 DDL 期间租约失效后必须阻断后续流程');
        } catch (LockUnavailable $error) {
            self::assertSame('expired', $error->reason());
        }

        self::assertFalse($migrationGate->isHeld(), '异常退出后 L3 迁移锁仍必须释放');
        self::assertTrue($grant->renewer->status()->lost);

        // 即使 DDL 已落库，旧执行器绝对不得激活制品
        $releaseLock = new ReleaseSwitchLock($releaseStore, 'pub-a', '/srv/assembly/public');
        try {
            $coord->activateRelease($grant, $releaseLock, '/srv/assembly/releases/rel-bad', null, 'rel-bad');
            self::fail('租约失效后不得激活制品');
        } catch (LockUnavailable $error) {
            self::assertSame('expired', $error->reason());
        }
        self::assertNull($releaseStore->currentReleaseId());
        $coord->abort($grant);
    }

    public function testMysqlDdlRequiresOpenIntentAndRejectsLostMigrationSession(): void
    {
        $clock = new SteppableClock(5000.0);
        $leaseBackend = new MemoryLeaseBackend($clock, str_repeat('a', 32));
        $gate = new MemorySingleFlight();
        $policy = LifecycleLeasePolicy::defaults();

        $coord = new LifecycleCoordinator(
            $leaseBackend,
            $this->registry(),
            $gate,
            $policy,
            new ExecutorLiveness(),
            new LockOrderGuard(),
            null,
            static fn (): float => $clock->now(),
        );

        $grant = $coord->begin('req-mysql-1', 'hash-mysql-1', 'cli', 'cli:migrate');
        $migrationGate = new MemoryMigrationGate('mysql:host');

        // 明确禁止把租约当 MySQL DDL 事务替代品：缺开放意图直接拒绝
        try {
            $coord->runMigration($grant, $migrationGate, static fn (): bool => true, 'mysql', null);
            self::fail('MySQL DDL 缺少开放迁移意图必须拒绝');
        } catch (LockUnavailable $error) {
            self::assertSame('mysql_ddl_unprotected', $error->reason());
        }

        // 迁移物理会话中断后，禁止通过自动重连继续使用
        $brokenGate = new MemoryMigrationGate('mysql:host', dropAfterStart: true);
        try {
            $coord->runMigration($grant, $brokenGate, static fn (): bool => true, 'mysql', 'intent-003');
            self::fail('迁移会话丢失后必须拒绝继续');
        } catch (LockUnavailable $error) {
            self::assertSame('session_broken', $error->reason());
        }

        $coord->abort($grant);
    }

    public function testReleaseLockRejectsSharedPublicDirectoryAndCasMismatch(): void
    {
        $clock = new SteppableClock(6000.0);
        $lease = DatabaseLease::create(
            LockResource::create(LifecycleLeasePolicy::LIFECYCLE_RESOURCE, LockResource::BACKEND_DATABASE),
            str_repeat('a', 32),
            random_bytes(32),
            1,
            30000,
            $clock->now(),
            'pgsql:gen1',
        );
        $store = new MemoryReleaseStore();
        $releaseLock = new ReleaseSwitchLock($store, 'pub-1', '/srv/assembly/public');

        try {
            $releaseLock->activate($lease, '/srv/assembly/public', null, 'rel-1');
            self::fail('禁止直接写公开装配目录');
        } catch (LockUnavailable $error) {
            self::assertSame('shared_assembly_forbidden', $error->reason());
        }

        $releaseLock->activate($lease, '/srv/assembly/releases/rel-1', null, 'rel-1');
        self::assertSame('rel-1', $store->currentReleaseId());

        try {
            $releaseLock->activate($lease, '/srv/assembly/releases/rel-2', 'wrong-prev', 'rel-2');
            self::fail('预期旧版本不匹配必须触发 CAS 冲突');
        } catch (LockUnavailable $error) {
            self::assertSame('release_conflict', $error->reason());
        }
    }

    public function testBootstrapExceptionAllowsHostInstallWithoutLeaseTable(): void
    {
        $clock = new SteppableClock(7000.0);
        $coord = new LifecycleCoordinator(
            new MemoryLeaseBackend($clock, str_repeat('a', 32)),
            $this->registry(),
            new MemorySingleFlight(),
            LifecycleLeasePolicy::defaults(),
            new ExecutorLiveness(),
            new LockOrderGuard(bootstrapMode: true),
            null,
            static fn (): float => $clock->now(),
        );
        $migrationGate = new MemoryMigrationGate('pgsql:host');
        $result = $coord->runBootstrapMigration($migrationGate, static fn (): string => 'host_bootstrapped');
        self::assertSame('host_bootstrapped', $result);
        self::assertFalse($migrationGate->isHeld());
    }
}

/** 单调可步进测试时钟（秒）。 */
final class SteppableClock
{
    public function __construct(private float $seconds)
    {
    }

    public function now(): float
    {
        return $this->seconds;
    }

    public function advance(float $deltaSeconds): void
    {
        $this->seconds += $deltaSeconds;
    }
}

/** 模拟独立续租通道：在阻塞 DDL 执行期间按步长触发续租。 */
final class SimulatedLeaseKeeper implements LeaseKeeperInterface
{
    public function __construct(
        private readonly SteppableClock $clock,
        private readonly float $stepSeconds,
        private readonly int $ticks,
    ) {
    }

    public function runWhileKeeping(callable $blockingWork, callable $renewTick): mixed
    {
        for ($i = 0; $i < $this->ticks; $i++) {
            $this->clock->advance($this->stepSeconds);
            $renewTick();
        }

        return $blockingWork();
    }
}

/** 内存租约状态共享仓（供多执行器共享同一权威锁行）。 */
final class MemoryLeaseRow
{
    public ?string $ownerId = null;

    public ?string $token = null;

    public int $fence = 0;

    public float $expireAt = 0.0;
}

/** 单元并发测试用权威租约后端。 */
final class MemoryLeaseBackend implements LeaseBackendInterface
{
    private readonly MemoryLeaseRow $row;

    public function __construct(
        private readonly SteppableClock $clock,
        private readonly string $ownerId,
        ?MemoryLeaseRow $shared = null,
    ) {
        $this->row = $shared ?? new MemoryLeaseRow();
    }

    public function withOwner(string $ownerId): self
    {
        return new self($this->clock, $ownerId, $this->row);
    }

    public function acquire(LockResource $resource, int $ttlMs): ?DatabaseLease
    {
        $now = $this->clock->now();
        if ($this->row->ownerId !== null && $this->row->expireAt > $now) {
            return null;
        }
        $token = random_bytes(32);
        $this->row->fence++;
        $this->row->ownerId = $this->ownerId;
        $this->row->token = $token;
        $this->row->expireAt = $now + ($ttlMs / 1000.0);

        return DatabaseLease::create(
            $resource,
            $this->ownerId,
            $token,
            $this->row->fence,
            $ttlMs,
            $now,
            'test:session:' . $this->ownerId,
        );
    }

    public function renew(DatabaseLease $lease): DatabaseLease
    {
        $now = $this->clock->now();
        if ($lease->expired($now) || $this->row->expireAt <= $now) {
            throw new LockUnavailable('expired', '测试租约已过期');
        }
        $this->assertMatches($lease);
        $this->row->expireAt = $now + ($lease->ttlMs() / 1000.0);

        return DatabaseLease::create(
            $lease->resource(),
            $lease->ownerId(),
            $lease->token(),
            $lease->fenceToken(),
            $lease->ttlMs(),
            $now,
            $lease->sessionGeneration(),
        );
    }

    public function release(DatabaseLease $lease): void
    {
        if (
            $this->row->ownerId === $lease->ownerId()
            && $this->row->token === $lease->token()
            && $this->row->fence === $lease->fenceToken()
        ) {
            $this->row->ownerId = null;
            $this->row->token = null;
            $this->row->expireAt = 0.0;
        }
    }

    public function guard(DatabaseLease $lease, Connection $transaction): void
    {
        $this->verify($lease);
    }

    public function verify(DatabaseLease $lease): void
    {
        $this->assertMatches($lease);
        if ($this->row->expireAt <= $this->clock->now()) {
            throw new LockUnavailable('expired', '权威租约已过期');
        }
    }

    private function assertMatches(DatabaseLease $lease): void
    {
        if (
            $this->row->ownerId !== $lease->ownerId()
            || $this->row->token !== $lease->token()
            || $this->row->fence !== $lease->fenceToken()
        ) {
            throw new LockUnavailable('fence_mismatch', '权威租约三件套不匹配');
        }
    }
}

/** 单元并发测试用 L0/L1 单飞门禁。 */
final class MemorySingleFlight implements SingleFlightGateInterface
{
    private ?SingleFlightTicket $active = null;

    private int $activeFence = 0;

    /** @var array<string, string> requestId => requestHash */
    private array $seenHashes = [];

    public function claim(
        string $requestId,
        string $requestHash,
        string $source,
        string $actorRef,
    ): SingleFlightTicket {
        if (isset($this->seenHashes[$requestId])) {
            if ($this->seenHashes[$requestId] !== $requestHash) {
                throw new LockUnavailable('idempotency_conflict', '同 requestId 请求摘要不一致');
            }
            if ($this->active !== null && $this->active->requestId === $requestId) {
                return new SingleFlightTicket($requestId, $requestHash, $source, $actorRef, true);
            }
        }
        if ($this->active !== null) {
            throw new LockUnavailable('single_flight_busy', '已有活动生命周期申请，不排队');
        }

        $ticket = new SingleFlightTicket($requestId, $requestHash, $source, $actorRef);
        $this->active = $ticket;
        $this->seenHashes[$requestId] = $requestHash;

        return $ticket;
    }

    public function bindFence(SingleFlightTicket $ticket, int $fenceToken): void
    {
        if ($this->active === null || $this->active->requestId !== $ticket->requestId) {
            throw new LockUnavailable('single_flight_missing', '无匹配活动申请');
        }
        if ($fenceToken < $this->activeFence) {
            throw new LockUnavailable('fence_mismatch', '绑定 fence 倒退');
        }
        $this->activeFence = $fenceToken;
    }

    public function settle(SingleFlightTicket $ticket, int $fenceToken, string $targetState): void
    {
        if ($this->active === null || $this->active->requestId !== $ticket->requestId) {
            throw new LockUnavailable('fence_mismatch', '申请已结案或易主');
        }
        if ($fenceToken < $this->activeFence) {
            throw new LockUnavailable('fence_mismatch', '旧 fence 不得提交终态：' . $targetState);
        }
        $this->active = null;
    }

    public function activeTicket(): ?SingleFlightTicket
    {
        return $this->active;
    }
}

/** 单元并发测试用 L3 迁移锁门禁。 */
final class MemoryMigrationGate implements MigrationGateInterface
{
    private bool $held = false;

    private int $checks = 0;

    public function __construct(
        private readonly string $targetId,
        private readonly bool $dropAfterStart = false,
    ) {
    }

    public function targetIdentity(): string
    {
        return $this->targetId;
    }

    public function acquire(): void
    {
        $this->held = true;
    }

    public function assertOwnership(): void
    {
        $this->checks++;
        if (!$this->held || ($this->dropAfterStart && $this->checks >= 2)) {
            $this->held = false;
            throw new LockUnavailable('session_broken', '迁移锁物理会话已断开');
        }
    }

    public function release(): void
    {
        $this->held = false;
    }

    public function isHeld(): bool
    {
        return $this->held;
    }
}

/** 单元并发测试用 L4 发布切换权威存储。 */
final class MemoryReleaseStore implements ReleaseSwitchStoreInterface
{
    private ?string $releaseId = null;

    private int $fence = 0;

    public function currentReleaseId(): ?string
    {
        return $this->releaseId;
    }

    public function currentFenceToken(): int
    {
        return $this->fence;
    }

    public function compareAndSwitch(
        string $publisherId,
        string $candidateDir,
        ?string $expectedReleaseId,
        string $targetReleaseId,
        int $fenceToken,
    ): void {
        if ($fenceToken < $this->fence) {
            throw new LockUnavailable('stale_fence', '旧 fence 不得切换发布');
        }
        if ($this->releaseId !== $expectedReleaseId) {
            throw new LockUnavailable('release_conflict', '预期旧版本不匹配，拒绝覆盖');
        }
        $this->releaseId = $targetReleaseId;
        $this->fence = $fenceToken;
    }
}
