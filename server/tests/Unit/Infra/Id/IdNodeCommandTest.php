<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeRow;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Tests\Support\FakeNodeStore;
use Sandadmin\Tests\Support\FakeIdWindowWitness;
use Sandadmin\Tests\Support\IdTestFactory;

/** fake witness 对抗：reserve/commit/seal 丢回复、旧令牌零行、上界只增、同身份回档冻结。 */
final class IdNodeCommandTest extends TestCase
{
    /** @return array{0:IdNodeCommand,1:FakeNodeStore,2:FakeIdWindowWitness,int} */
    private function fixture(int $dbMs = 0): array
    {
        $dbMs = $dbMs > 0 ? $dbMs : (int) floor(microtime(true) * 1000);
        $store = new FakeNodeStore($dbMs);
        $store->registerRange(100, 109, 'test-deployment', 'fixed');
        $witness = new FakeIdWindowWitness($store->targetIdentity());
        $witness->addDeployment('test-deployment', 'fixed', 100, 109);
        $command = new IdNodeCommand($store, $witness, IdTestFactory::config(), null, static fn (): int => 1001);

        return [$command, $store, $witness, $dbMs];
    }

    public function testAcquireCommitsWindowOnlyAfterReserveAndSeal(): void
    {
        [$command, $store, $witness, $dbMs] = $this->fixture();
        $window = $command->acquire(100);
        self::assertSame($dbMs, $window->startMs);
        self::assertSame($dbMs + 10000, $window->endMs);
        $row = $store->row(100);
        self::assertSame($window->endMs, $row?->reservedUntilMs);
        self::assertSame($window->endMs, $witness->readNode(100)->confirmedUntilMs);
    }

    public function testReserveLostReplyDoesNotWriteDatabase(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $witness->loseReserveResponse();
        try {
            $command->acquire(100);
            self::fail('reserve 回复丢失不得继续写主库');
        } catch (\Throwable) {
        }
        self::assertFalse((bool) $store->row(100)?->occupied());
        self::assertNotNull($witness->readNode(100)->pending);
    }

    public function testCommitLostReplyFusesOperationAndKeepsPending(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $store->loseCommitOnce();
        try {
            $command->acquire(100);
            self::fail('提交结果不明必须拒绝启用许可');
        } catch (\Throwable) {
        }
        self::assertNotNull($witness->readNode(100)->pending);
        $witness->advance(2001);
        self::assertSame('frozen', $witness->readDomain()->state);
    }

    public function testSealLostReplyDoesNotActivateToken(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $witness->loseSealResponse();
        try {
            $command->acquire(100);
            self::fail('seal 回复丢失不得返回本地许可');
        } catch (\Throwable) {
        }
        self::assertTrue((bool) $store->row(100)?->occupied());
        self::assertNull($witness->readNode(100)->pending);
    }

    public function testNextOwnerStartsAtPreviousWatermarkAndReleaseNeverLowersIt(): void
    {
        [$command, $store] = $this->fixture();
        $first = $command->acquire(100);
        $command->release($first);
        $row = $store->row(100);
        self::assertFalse((bool) $row?->occupied());
        self::assertSame($first->endMs, $row?->reservedUntilMs);
        $second = $command->acquire(100);
        self::assertGreaterThanOrEqual($first->endMs, $second->startMs);
        self::assertGreaterThan($second->startMs, $second->endMs);
    }

    public function testStaleOwnerConditionalWriteAffectsZeroRows(): void
    {
        [$command, $store] = $this->fixture();
        $first = $command->acquire(100);
        $store->forceRow(new IdNodeRow(100, 'test-deployment', 'fixed', str_repeat('b', 32), random_bytes(32), $first->dbExpireMs + 1000, $first->startMs, $first->endMs));
        $command->release($first);
        self::assertSame(str_repeat('b', 32), $store->row(100)?->ownerId);
        try {
            $command->renew($first);
            self::fail('旧令牌续租必须失败');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::RenewFailed, $error->reason);
        }
    }

    public function testSameIdentityRollbackLosesWatermarkAndRefusesAcquire(): void
    {
        [$command, $store] = $this->fixture();
        $first = $command->acquire(100);
        $store->forceRow(new IdNodeRow(100, 'test-deployment', 'fixed', null, null, null, null, null));
        try {
            $command->acquire(100);
            self::fail('业务库同身份回档后不得按低水位重发');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
        self::assertFalse($first->token() === '');
    }

    public function testFrozenDomainRejectsAcquire(): void
    {
        [$command, , $witness] = $this->fixture();
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        try {
            $command->acquire(100);
            self::fail('冻结域必须拒发');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::Frozen, $error->reason);
        }
    }
    public function testDatabaseClockRegressionBeforeCommitFusesOperation(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $store->shiftClockOnWrite(-1);
        try {
            $command->acquire(100);
            self::fail('主库时钟回退必须熔断本次 token');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::ClockFault, $error->reason);
        }
        self::assertNotNull($witness->readNode(100)->pending);
    }

    public function testDatabaseClockJumpBeyondMonotonicBudgetFusesOperation(): void
    {
        [$command, $store] = $this->fixture();
        $store->shiftClockOnWrite(251);
        try {
            $command->acquire(100);
            self::fail('主库时钟推进脱离单调钟预算必须熔断本次 token');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::ClockFault, $error->reason);
        }
    }

    public function testRecoverRestoresWitnessWatermarkAndNeverUsedRows(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $first = $command->acquire(100);
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        $store->removeNode(100);
        $store->removeNode(101);
        $command->recover(IdTestFactory::recoveryEvidence());
        self::assertSame('active', $witness->readDomain()->state);
        $restored = $store->row(100);
        self::assertNotNull($restored);
        self::assertSame($first->endMs, $restored->reservedUntilMs);
        self::assertFalse($restored->occupied());
        $neverUsed = $store->row(101);
        self::assertNotNull($neverUsed);
        self::assertNull($neverUsed->reservedUntilMs);
    }

    public function testRecoverKeepsFrozenWhenDatabaseWatermarkExceedsEvidence(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $first = $command->acquire(100);
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        $store->forceRow(new IdNodeRow(100, 'test-deployment', 'fixed', null, null, null, null, $first->endMs + 1));
        try {
            $command->recover(IdTestFactory::recoveryEvidence());
            self::fail('业务库水位高于见证证据时禁止覆盖恢复');
        } catch (\Throwable) {
        }
        self::assertSame('frozen', $witness->readDomain()->state);
        self::assertSame($first->endMs + 1, $store->row(100)?->reservedUntilMs);
    }

    public function testAcquireRejectsWhenAnyConfiguredRangeRowMissing(): void
    {
        [$command, $store] = $this->fixture();
        $store->removeNode(109);
        try {
            $command->acquire(100);
            self::fail('配置号段缺永久行时 worker 不得抢建或领取');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
    }

    public function testLeaseScanSkipsOnlyBusyNodes(): void
    {
        $dbMs = (int) floor(microtime(true) * 1000);
        $store = new FakeNodeStore($dbMs);
        $store->registerRange(100, 109, 'test-deployment', 'lease');
        $witness = new FakeIdWindowWitness($store->targetIdentity());
        $witness->addDeployment('test-deployment', 'lease', 100, 109);
        $config = IdTestFactory::config(['allocation_mode' => 'lease', 'node_id' => '']);
        $firstCommand = new IdNodeCommand($store, $witness, $config, null, static fn (): int => 1001);
        $firstCommand->acquire(100);
        $secondCommand = new IdNodeCommand($store, $witness, $config, null, static fn (): int => 1001);
        $window = $secondCommand->acquireAvailable();
        self::assertNotNull($window);
        self::assertSame(101, $window->nodeId);
    }

    public function testExpiredOwnerIsReplacedAndOldTokenCannotRewriteRows(): void
    {
        [$firstCommand, $store, $witness] = $this->fixture();
        $first = $firstCommand->acquire(100);
        $store->advance(15001);
        $secondCommand = new IdNodeCommand($store, $witness, IdTestFactory::config(), null, static fn (): int => 1001);
        $second = $secondCommand->acquire(100);
        self::assertGreaterThanOrEqual($first->endMs, $second->startMs);
        self::assertNotSame($first->ownerId, $second->ownerId);
        $firstCommand->release($first);
        $row = $store->row(100);
        self::assertNotNull($row);
        self::assertSame($second->ownerId, $row->ownerId);
        self::assertSame($second->endMs, $row->reservedUntilMs);
        try {
            $firstCommand->renew($first);
            self::fail('被后继取代的旧 token 续租必须失败');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::RenewFailed, $error->reason);
        }
    }


    public function testProductionAdmissionIsAttestedByWitness(): void
    {
        [, $store, $witness] = $this->fixture();
        $config = IdTestFactory::config(['production_evidence' => IdTestFactory::registrationEvidence()]);
        $command = new IdNodeCommand($store, $witness, $config, null, static fn (): int => 1001);
        $command->assertProductionAdmission();
        self::assertSame(1, $witness->productionAttestations);
    }

    public function testRegistrationRequiresWitnessAuthorizationBeforePermanentRows(): void
    {
        $dbMs = (int) floor(microtime(true) * 1000);
        $store = new FakeNodeStore($dbMs);
        $witness = new FakeIdWindowWitness($store->targetIdentity());
        $command = new IdNodeCommand($store, $witness, IdTestFactory::config(), null, static fn (): int => 1001);
        $badEvidence = str_replace(IdTestFactory::target()->digest(), 'sha256:' . str_repeat('0', 64), IdTestFactory::registrationEvidence());
        try {
            $command->registerRange($badEvidence);
            self::fail('未绑定物理目标的登记授权必须拒绝');
        } catch (SnowflakeUnavailableException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame([], $store->listRange(100, 109));

        $command->registerRange(IdTestFactory::registrationEvidence());
        self::assertCount(10, $store->listRange(100, 109));
        self::assertSame('active', $witness->readDomain()->state);
        self::assertSame(100, $witness->readNode(100)->nodeId);
    }

    public function testFreezeRequiresBoundApprovalEvidenceBeforeFreezing(): void
    {
        [$command, , $witness] = $this->fixture();
        $badEvidence = str_replace(IdTestFactory::target()->digest(), 'sha256:' . str_repeat('0', 64), IdTestFactory::registrationEvidence());
        try {
            $command->freeze($badEvidence);
            self::fail('未绑定当前物理目标的冻结证据必须拒绝');
        } catch (SnowflakeUnavailableException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame('active', $witness->readDomain()->state);
        $command->freeze(IdTestFactory::freezeEvidence());
        self::assertSame('frozen', $witness->readDomain()->state);
    }

    public function testRecoveryRequiresIsolationEvidenceBeforeRepair(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $first = $command->acquire(100);
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        $store->removeNode(100);
        $badEvidence = str_replace('old_primary_isolation=isolation-review-001;', '', IdTestFactory::recoveryEvidence());
        try {
            $command->recover($badEvidence);
            self::fail('缺旧写主隔离证据不得修复或开放新代次');
        } catch (SnowflakeUnavailableException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame('frozen', $witness->readDomain()->state);
        self::assertNull($store->row(100));
        self::assertGreaterThan(0, $first->endMs);
    }

    public function testRecoveryWitnessRefusalLeavesPermanentRowsUntouched(): void
    {
        [$command, $store, $witness] = $this->fixture();
        $command->acquire(100);
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        $store->removeNode(100);
        $witness->rejectRecoveryAuthorization();
        try {
            $command->recover(IdTestFactory::recoveryEvidence());
            self::fail('见证端拒绝恢复授权时不得修复主库永久行');
        } catch (SnowflakeUnavailableException) {
            $this->addToAssertionCount(1);
        }
        self::assertNull($store->row(100));
        self::assertSame('frozen', $witness->readDomain()->state);
    }

    public function testAcquireRejectsWhenMigrationLedgerDoesNotProve0008(): void
    {
        [$command, $store] = $this->fixture();
        $store->markMigrationMissing();
        try {
            $command->acquire(100);
            self::fail('未证明执行 0008 时不得挂载发号器');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WatermarkLost, $error->reason);
        }
    }


    public function testReserveRaceSkipsBusyNodeAndContinuesBoundedScan(): void
    {
        [$command, , $witness] = $this->fixture();
        $witness->competeInReserve();
        $window = $command->acquireAvailable();
        self::assertNotNull($window);
        self::assertSame(101, $window->nodeId);
        self::assertNotNull($witness->readNode(100)->pending);
    }

    public function testFrozenRecoveryCanRetargetReplacementPrimaryAfterWitnessAuthorization(): void
    {
        $dbMs = (int) floor(microtime(true) * 1000);
        $oldTarget = new IdNodeTarget('postgres', 'old-primary', 'sand_test', 'public', '127.0.0.1', 5432);
        $newTarget = IdTestFactory::target();
        $oldStore = new FakeNodeStore($dbMs, $oldTarget);
        $oldStore->registerRange(100, 109, 'test-deployment', 'fixed');
        $witness = new FakeIdWindowWitness($oldTarget);
        $witness->addDeployment('test-deployment', 'fixed', 100, 109);
        $config = IdTestFactory::config();
        $oldCommand = new IdNodeCommand($oldStore, $witness, $config, null, static fn (): int => 1001);
        $first = $oldCommand->acquire(100);
        $freezeEvidence = str_replace($newTarget->digest(), $oldTarget->digest(), IdTestFactory::freezeEvidence());
        $witness->freeze($freezeEvidence, 1);

        $newStore = new FakeNodeStore($dbMs, $newTarget);
        foreach ($oldStore->listRange(100, 109) as $row) {
            $newStore->forceRow($row);
        }
        $newCommand = new IdNodeCommand($newStore, $witness, $config, null, static fn (): int => 1001);
        $newCommand->recover(IdTestFactory::recoveryEvidence());
        self::assertTrue($witness->readDomain()->target->sameAs($newTarget));
        self::assertSame($first->endMs, $newStore->row(100)?->reservedUntilMs);
        $next = $newCommand->acquire(100);
        self::assertGreaterThanOrEqual($first->endMs, $next->startMs);
    }

    public function testRecoveryRestoresNumericDeploymentKeys(): void
    {
        $dbMs = (int) floor(microtime(true) * 1000);
        $store = new FakeNodeStore($dbMs);
        $store->registerRange(100, 102, '123', 'fixed');
        $witness = new FakeIdWindowWitness($store->targetIdentity());
        $witness->addDeployment('123', 'fixed', 100, 102);
        $config = IdTestFactory::config(['deployment_key' => '123', 'node_range' => '100-102']);
        $command = new IdNodeCommand($store, $witness, $config, null, static fn (): int => 1001);
        $first = $command->acquire(100);
        $witness->freeze(IdTestFactory::freezeEvidence(), 1);
        $store->removeNode(100);
        $command->recover(IdTestFactory::recoveryEvidence());
        $restored = $store->row(100);
        self::assertNotNull($restored);
        self::assertSame('123', $restored->deploymentKey);
        self::assertSame($first->endMs, $restored->reservedUntilMs);
        self::assertSame('active', $witness->readDomain()->state);
    }
}
