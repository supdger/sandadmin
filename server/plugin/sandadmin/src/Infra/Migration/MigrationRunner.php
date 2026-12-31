<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationDownDeniedException;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\Exception\MigrationFailedException;
use Sandadmin\Infra\Migration\Exception\MigrationNotStartedConsistencyException;
use Sandadmin\Infra\Migration\Exception\MigrationNotStartedException;
use Sandadmin\Infra\Migration\Exception\MigrationZeroWriteProof;

/**
 * 统一迁移执行器：先持久化意图，再执行迁移；主账本更新与意图结案同事务。
 * 普通 up/down 遇开放意图一律停止，任何恢复动作只经 reconcile 按证据人工结案。
 */
final class MigrationRunner
{
    private readonly MigrationLedger $ledger;
    private readonly MigrationLock $lock;
    private readonly MigrationJournal $journal;
    private readonly MigrationDownPolicy $downPolicy;
    private ?MigrationDialect $dialect = null;
    private ?MigrationSchema $schema = null;
    /** @var array{dialect: string, server_id: string, database: string, schema: string, database_oid: int|string|null, role: string}|null */
    private ?array $protectedTarget = null;

    /**
     * @param (\Closure(string, string): void)|null $onTableLocked 回退窗口持排他表锁后、执行删表前的同步钩子（仅用于集成测试协调迟到连接，生产默认 null）
     * @param (\Closure(string, MigrationFile, string): void)|null $statementValidator 执行每条业务 SQL 前的同步核验；抛错即不发送该 SQL
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly MigrationCatalog $catalog,
        private readonly RecoveryPointProvider $recoveryPoint,
        private readonly string $actor,
        ?MigrationSchema $schema = null,
        ?MigrationDownPolicy $downPolicy = null,
        private readonly ?\Closure $onTableLocked = null,
        private readonly ?\Closure $statementValidator = null,
    ) {
        $this->ledger = new MigrationLedger($conn);
        $this->lock = new MigrationLock($conn);
        $this->journal = new MigrationJournal($conn);
        $this->schema = $schema;
        $this->downPolicy = $downPolicy ?? MigrationDownPolicy::production();
    }

    public function lockKey(): int
    {
        return $this->lock->key();
    }

    /**
     * 释放失败不能吞掉迁移原失败类别：把锁异常写入新消息，原异常作为 previous 保留。
     */
    private function releaseLockAfter(?\Throwable $primaryError): void
    {
        try {
            $this->lock->release();

            return;
        } catch (\Throwable $releaseError) {
            if (!$primaryError instanceof \Throwable) {
                throw $releaseError;
            }
        }
        $message = $primaryError->getMessage() . '；同时迁移锁释放结果未知：' . $releaseError->getMessage();
        if ($primaryError instanceof MigrationFailedException) {
            throw new MigrationFailedException($message, 0, $primaryError);
        }
        if ($primaryError instanceof MigrationConsistencyException) {
            throw new MigrationConsistencyException($message, 0, $primaryError);
        }
        if ($primaryError instanceof MigrationBusyException) {
            throw new MigrationBusyException($message, 0, $primaryError);
        }
        if ($primaryError instanceof MigrationDownDeniedException) {
            throw new MigrationDownDeniedException($primaryError);
        }
        throw new MigrationException($message, 0, $primaryError);
    }

    /**
     * 升级：按命名空间、版本顺序执行所有未应用的迁移。
     *
     * @return array{recovery_point: string, executed: list<array{namespace: string, version: string, execution_ms: int}>, batch_id: string|null}
     */
    public function upgrade(?string $to = null, ?string $expectedTarget = null): array
    {
        $writePossible = false;
        try {
            if ($to !== null && preg_match('/^\d{4}$/', $to) !== 1) {
                throw new MigrationException('目标版本必须是四位数字');
            }
            $this->assertNoOuterTransaction();
            $this->assertSupportedPlatform();

            $this->lock->acquire();
            $primaryError = null;
            try {
                $this->beginProtectedSession();
                if ($expectedTarget !== null && !hash_equals($expectedTarget, self::hashCanonical($this->protectedTarget()))) {
                    throw new MigrationConsistencyException('迁移前记录的数据库目标与当前连接不一致，拒绝执行');
                }
                $this->assertNoOpenAttempt();
                $this->assertLedgerConsistent();
                $this->assertLedgerBootstrapAllowed();
                $pending = $this->pendingUpgrades($to);
                if ($pending === []) {
                    $this->assertAppliedStructure();
                    return ['recovery_point' => '', 'executed' => [], 'batch_id' => null];
                }
                $schema = $this->requireVerifiedSchema();
                $target = $this->protectedTarget();
                $reference = $this->recoveryPoint->describe();
                // 只核验当前批次入口边界；后续版本的前态由前一份迁移结案后的终态自然形成，
                // 不得在 0000 时提前要求 0001/0002 等中间结构已经存在。
                $first = $pending[0];
                $this->assertStructureAt($first->namespace, $this->previousVersion($first->version));

                $batchId = bin2hex(random_bytes(16));
                $planHash = $this->planHash('up', $pending, $schema, $target);
                $this->assertProtectedSession();
                // bootstrap 会写入意图表；从这一点起任何失败都只能按“可能已动库”保守处理。
                $writePossible = true;
                $this->journal->bootstrap();
                $done = [];
                foreach ($pending as $file) {
                    $done[] = [
                        'namespace' => $file->namespace,
                        'version' => $file->version,
                        'execution_ms' => $this->applyWithIntent($file, 'up', $batchId, $planHash, $schema, $target, $reference),
                    ];
                }

                return ['recovery_point' => $reference, 'executed' => $done, 'batch_id' => $batchId];
            } catch (\Throwable $error) {
                $primaryError = $error;
                throw $error;
            } finally {
                $this->releaseLockAfter($primaryError);
            }
        } catch (\Throwable $error) {
            // 写入前失败必须同时给包层零写证据、给迁移调用方保留原类别。
            $specific = $error instanceof Exception\MigrationBusyException
                || $error instanceof Exception\MigrationFailedException
                || $error instanceof Exception\MigrationDownDeniedException;
            if (!$writePossible && !$error instanceof MigrationZeroWriteProof) {
                if ($error instanceof Exception\MigrationConsistencyException) {
                    throw new MigrationNotStartedConsistencyException('迁移未进入写入阶段：' . $error->getMessage(), 0, $error);
                }
                if (!$specific) {
                    throw new MigrationNotStartedException('迁移未进入写入阶段：' . $error->getMessage(), 0, $error);
                }
            }
            throw $error;
        }
    }

    /**
     * 回退：把指定命名空间回退到版本 $to（含），倒序执行各版本的 .down.sql。
     *
     * @return array{recovery_point: string, executed: list<array{namespace: string, version: string, execution_ms: int}>, batch_id: string|null}
     */
    public function downgrade(string $namespace, string $to): array
    {
        if (preg_match('/^\d{4}$/', $to) !== 1) {
            throw new MigrationException('目标版本必须是四位数字');
        }
        $this->assertNoOuterTransaction();
        $this->assertSupportedPlatform();
        // 两层门禁都在取锁和任何写入前完成；建连前门由 CLI 先执行一次。
        $this->downPolicy->assertEnvironment();
        $this->downPolicy->assertTarget($this->conn, $this->dialect());

        $this->lock->acquire();
        $primaryError = null;
        try {
            $this->beginProtectedSession();
            $this->assertNoOpenAttempt();
            $this->assertLedgerConsistent();
            $files = $this->catalog->forNamespace($namespace);
            if ($files === []) {
                throw new MigrationException("命名空间 {$namespace} 没有迁移文件");
            }
            $fileByVersion = [];
            foreach ($files as $file) {
                $fileByVersion[$file->version] = $file;
            }
            if ($to !== '0000' && !isset($fileByVersion[$to])) {
                throw new MigrationException("目标版本 {$to} 在命名空间 {$namespace} 里不存在");
            }
            $appliedVersions = [];
            foreach ($this->ledger->rows() as $row) {
                if ($row->namespace === $namespace && $row->status === 'applied') {
                    $appliedVersions[] = $row->version;
                }
            }
            if ($to !== '0000' && !in_array($to, $appliedVersions, true)) {
                throw new MigrationException("目标版本 {$to} 未处于 applied 状态，无法作为回退边界");
            }
            $planVersions = array_values(array_filter(
                $appliedVersions,
                static fn (string $version): bool => $version > $to,
            ));
            rsort($planVersions, SORT_STRING);
            $plan = [];
            foreach ($planVersions as $version) {
                $file = $fileByVersion[$version] ?? null;
                if (!$file instanceof MigrationFile || !$file->hasDown()) {
                    throw new MigrationException("迁移 {$namespace}/{$version} 没有回退文件，无法回退到 {$to}");
                }
                if (MigrationRetirement::isRetired($file)) {
                    throw new MigrationException("D01 退役迁移 {$namespace}/{$version} 冻结不再执行 down；跨退役区间回退必须先由独立插件接管或从备份恢复");
                }
                $plan[] = $file;
            }
            if ($plan === []) {
                return ['recovery_point' => '', 'executed' => [], 'batch_id' => null];
            }
            $schema = $this->requireVerifiedSchema();
            $target = $this->protectedTarget();
            $reference = $this->recoveryPoint->describe();
            $this->assertDownPreflight($plan);
            $highest = $plan[0]->version;
            $this->assertStructureAt($namespace, $highest);

            $batchId = bin2hex(random_bytes(16));
            $planHash = $this->planHash('down', $plan, $schema, $target);
            $this->assertProtectedSession();
            $this->journal->bootstrap();
            $done = [];
            foreach ($plan as $file) {
                $done[] = [
                    'namespace' => $namespace,
                    'version' => $file->version,
                    'execution_ms' => $this->applyWithIntent($file, 'down', $batchId, $planHash, $schema, $target, $reference),
                ];
            }

            return ['recovery_point' => $reference, 'executed' => $done, 'batch_id' => $batchId];
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * 与 upgrade、reconcile 共用写主会话和迁移锁。恢复动作必须在回调内完成，
     * 否则查账后、回退文件前仍可能有迁移结案。
     *
     * @param (\Closure(array{applied: list<string>, open: bool, target: string}): void)|null $inspect
     * @return array{applied: list<string>, open: bool, target: string}
     */
    public function ledgerState(string $namespace, ?\Closure $inspect = null): array
    {
        $this->assertNoOuterTransaction();
        $this->assertSupportedPlatform();
        $this->lock->acquire();
        $primaryError = null;
        try {
            $this->beginProtectedSession();
            $target = self::hashCanonical($this->protectedTarget());
            $shape = $this->ledger->shape();
            // 仅首次迁移前允许空库。恢复时两本账必须可见，缺表不能当成没有执行过。
            $empty = $inspect === null && $shape === MigrationLedger::SHAPE_MISSING && !$this->journal->exists();
            $current = in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true);
            if (!$empty && !$current) {
                throw new MigrationConsistencyException('无法确认迁移账本和意图表，请核对原数据库与表结构');
            }
            $applied = [];
            foreach ($empty ? [] : $this->ledger->rows(required: true) as $row) {
                if ($row->namespace !== $namespace) {
                    continue;
                }
                if ($row->status === 'applied' && $row->direction === 'up') {
                    $applied[] = $row->version;
                } elseif ($row->status !== 'rolled_back' || $row->direction !== 'down') {
                    throw new MigrationConsistencyException('迁移账本存在未确认的版本，请先核查迁移状态');
                }
            }
            $open = false;
            foreach ($empty ? [] : $this->journal->openAttempts(required: true) as $attempt) {
                if ($attempt->namespace === $namespace) {
                    $open = true;
                    break;
                }
            }
            $this->assertProtectedSession();
            $state = ['applied' => $applied, 'open' => $open, 'target' => $target];
            if ($inspect !== null) {
                $inspect->__invoke($state);
            }

            return $state;
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * 只读状态：不建表、不修数据、不写意图；仍在同一无等待会话锁内读取。
     *
     * @return array{rows: list<LedgerRow>, pending: list<MigrationFile>, open_attempts: list<MigrationAttempt>, ledger_shape: string, target: array<string, mixed>|null}
     */
    public function status(): array
    {
        $this->assertSupportedPlatform();

        $this->lock->acquire();
        $primaryError = null;
        try {
            $shape = $this->ledger->shape();
            $rows = in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)
                ? $this->ledger->rows()
                : [];
            $applied = $this->appliedKeys($rows);
            $pending = array_values(array_filter(
                MigrationRetirement::sequence($this->catalog->all()),
                static fn (MigrationFile $file): bool => !isset($applied[$file->namespace . "\0" . $file->version]),
            ));
            $target = null;
            try {
                $target = MigrationDownPolicy::probeTarget($this->conn, $this->dialect());
            } catch (\Throwable) {
                $target = null;
            }

            return [
                'rows' => $rows,
                'pending' => $pending,
                'open_attempts' => $this->journal->openAttempts(),
                'ledger_shape' => $shape,
                'target' => $target,
            ];
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * 只读诊断：返回形状、开放尝试、可行动作和结构差异路径。
     *
     * @return array<string, mixed>
     */
    public function diagnose(?string $attemptId = null): array
    {
        $this->assertSupportedPlatform();

        $this->lock->acquire();
        $primaryError = null;
        try {
            $attempt = $attemptId === null ? null : $this->journal->find($attemptId);
            $open = $this->journal->openAttempts();
            $shape = $this->ledger->shape();
            $rows = in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)
                ? $this->ledger->rows()
                : [];
            $schemaProblems = [];
            $schema = $this->loadSchema();
            if (!$schema instanceof MigrationSchema) {
                $schemaProblems[] = '结构清单缺失';
            } else {
                $liveAttempt = $attempt instanceof MigrationAttempt ? $attempt : ($open[0] ?? null);
                $schemaProblems = $schema->catalogProblems($this->catalog);
                $schemaProblems = array_merge(
                    $schemaProblems,
                    $this->diagnoseLiveStructure($liveAttempt, $rows, $shape),
                );
            }
            $actions = [];
            if ($attempt instanceof MigrationAttempt && $attempt->isOpen()) {
                if ($attempt->state === MigrationAttempt::STATE_PREPARED) {
                    $actions[] = 'abort';
                }
                if (in_array($attempt->state, [MigrationAttempt::STATE_EXECUTING, MigrationAttempt::STATE_SQL_DONE], true)) {
                    $actions[] = 'finalize-if-evidence-complete';
                    $actions[] = 'abort-if-restored-to-original-boundary';
                }
            }

            return [
                'ledger_shape' => $shape,
                'open_attempts' => $open,
                'attempt' => $attempt,
                'schema_problems' => $schemaProblems,
                'available_actions' => $actions,
                'rows' => $rows,
            ];
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * 人工结案。结案动作不执行业务迁移 SQL；finalize 只补账本转换/记账。
     *
     * @param 'abort'|'finalize' $resolve
     */
    public function reconcile(string $attemptId, string $resolve, string $evidence): void
    {
        if (!ManualRecoveryPoint::validReference($evidence)) {
            throw new MigrationException('reconcile 结案动作或证据引用非法');
        }
        $this->assertNoOuterTransaction();
        $this->assertSupportedPlatform();

        $this->lock->acquire();
        $primaryError = null;
        try {
            $this->beginProtectedSession();
            $attempt = $this->journal->find($attemptId);
            if (!$attempt instanceof MigrationAttempt) {
                throw new MigrationConsistencyException("迁移意图 {$attemptId} 不存在或标识非法");
            }
            $target = $this->protectedTarget();
            if (!hash_equals($attempt->targetHash, self::hashCanonical($target))) {
                throw new MigrationConsistencyException('迁移意图绑定的物理目标与当前连接不一致');
            }
            if ($attempt->direction === 'down') {
                $this->downPolicy->assertEnvironment();
                $this->downPolicy->assertTarget($this->conn, $this->dialect());
            }
            $this->assertLedgerConsistent();
            $this->assertAttemptEvidence($attempt);
            if (!$attempt->isOpen()) {
                $this->assertTerminalAttemptConsistent($attempt, $resolve);

                return;
            }
            if ($resolve === 'abort') {
                $this->abortAttempt($attempt, $evidence);

                return;
            }
            $this->finalizeAttempt($attempt, $evidence);

            return;
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * 显式接管已发布的空旧账本 + 完整 0001 基线。只转换账本并记账，不执行基线 SQL。
     */
    public function adoptLegacyBaseline(string $recoveryReference, string $evidence): void
    {
        if (!ManualRecoveryPoint::validReference($recoveryReference) || !ManualRecoveryPoint::validReference($evidence)) {
            throw new MigrationException('基线接管的恢复点或证据引用非法');
        }
        $this->assertNoOuterTransaction();
        $this->assertSupportedPlatform();

        $this->lock->acquire();
        $primaryError = null;
        try {
            $this->beginProtectedSession();
            $this->assertNoOpenAttempt();
            $shape = $this->ledger->shape();
            $isAdoptableShape = $shape === MigrationLedger::SHAPE_LEGACY
                || in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true);
            if (!$isAdoptableShape || $this->ledger->rowCount() !== 0) {
                throw new MigrationConsistencyException('只有空旧形或空新形账本且完整 0001 结构可显式接管');
            }
            $file = $this->catalog->forNamespace('host')[0] ?? null;
            if (!$file instanceof MigrationFile || $file->version !== '0001') {
                throw new MigrationConsistencyException('迁移目录缺少 host/0001 基线文件');
            }
            $schema = $this->requireVerifiedSchema();
            $target = $this->protectedTarget();
            $this->assertStructureAt('host', '0001');
            $batchId = bin2hex(random_bytes(16));
            $planHash = $this->planHash('up', [$file], $schema, $target);
            $this->assertProtectedSession();
            $this->journal->bootstrap();
            $attempt = MigrationAttempt::prepared(
                $batchId,
                'host',
                '0001',
                'up',
                'adopt_baseline',
                $file->name,
                $file->checksum,
                $file->checksum,
                self::hashCanonical($target),
                $schema->manifestHash(),
                $planHash,
                $recoveryReference,
                $this->actor,
                1,
                $this->dialect(),
            );
            $this->journal->insertPrepared($attempt);
            $this->journal->markExecuting($attempt);
            $this->assertProtectedSession();
            $start = microtime(true);
            if ($this->dialect() === MigrationDialect::Mysql) {
                // MySQL 单条 ALTER 原子完成账本转换；中断后重新接管时形状可能已是新形，
                // 只有旧形才补 ALTER，随后统一复核形状再进入同一个 DML 结案事务。
                if ($this->ledger->shape() === MigrationLedger::SHAPE_LEGACY) {
                    $this->ledger->upgradeLegacyShape();
                }
                if (!in_array($this->ledger->shape(), [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)) {
                    throw new MigrationConsistencyException('MySQL 基线接管 ALTER 后账本形状核验失败，保留开放意图');
                }
            }
            $this->assertProtectedSession();
            $this->conn->beginTransaction();
            try {
                if ($this->dialect() === MigrationDialect::Postgres
                    && $this->ledger->shape() === MigrationLedger::SHAPE_LEGACY) {
                    $this->ledger->upgradeLegacyShape();
                }
                $this->ledger->record($file, 'up', 'applied', $file->name, $file->checksum, $this->actor, $this->elapsedMs($start));
                $this->journal->closeInTransaction(
                    $attempt,
                    MigrationAttempt::STATE_EXECUTING,
                    0,
                    MigrationAttempt::STATE_SUCCEEDED,
                    $evidence,
                    $this->actor,
                );
                $this->assertProtectedSession();
                $this->conn->commit();
            } catch (\Throwable $error) {
                if ($this->conn->isTransactionActive()) {
                    $this->conn->rollBack();
                }
                throw new MigrationConsistencyException('基线接管账本转换或结案结果未知，保留开放意图', 0, $error);
            }

            return;
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            $this->releaseLockAfter($primaryError);
        }
    }

    /**
     * MySQL 失败文案保留给诊断输出：不再把新失败写进主账本 failed。
     */
    public static function mysqlFailureMessage(string $action, string $filename, string $error): string
    {
        return "{$action} {$filename} 执行失败，开放迁移意图已保留。MySQL DDL 逐语句隐式提交，"
            . '已成功执行的语句不会回滚，库中可能残留半成品结构；'
            . '禁止自动重放，须诊断后由 reconcile 按证据人工结案。';
    }

    /** @return list<MigrationFile> */
    private function pendingUpgrades(?string $to): array
    {
        $rows = $this->ledger->rows();
        $applied = $this->appliedKeys($rows);
        $pending = [];
        foreach (MigrationRetirement::sequence($this->catalog->all()) as $file) {
            $key = $file->namespace . "\0" . $file->version;
            if (isset($applied[$key])) {
                continue;
            }
            if ($to !== null && $file->version > $to) {
                continue;
            }
            $pending[] = $file;
        }

        return $pending;
    }

    /**
     * 账本已是最新也不能替代结构核验：人为改表、补表或漏表都必须 fail-closed。
     */
    private function assertAppliedStructure(): void
    {
        foreach ($this->resolveAppliedBoundaries($this->ledger->rows()) as $namespace => $version) {
            $this->assertStructureAt($namespace, $version);
        }
    }

    /**
     * @param list<LedgerRow> $rows
     * @return array<string, string>
     */
    private function resolveAppliedBoundaries(array $rows): array
    {
        $namespaces = [];
        foreach ($this->catalog->all() as $file) {
            $namespaces[$file->namespace] = true;
        }
        $applied = [];
        foreach (array_keys($namespaces) as $namespace) {
            $applied[$namespace] = [];
        }
        foreach ($rows as $row) {
            if (isset($applied[$row->namespace]) && $row->status === 'applied') {
                $applied[$row->namespace][] = $row->version;
            }
        }
        $boundaries = [];
        foreach ($applied as $namespace => $versions) {
            sort($versions, SORT_STRING);
            $boundaries[$namespace] = $versions === [] ? '0000' : $versions[count($versions) - 1];
        }

        return $boundaries;
    }

    /**
     * 诊断必须同时回答「文件清单是否一致」与「活库是否仍在应有边界」。
     *
     * @param list<LedgerRow> $rows
     * @return list<string>
     */
    private function diagnoseLiveStructure(?MigrationAttempt $attempt, array $rows, string $shape): array
    {
        $checks = [];
        if ($attempt instanceof MigrationAttempt && $attempt->isOpen()) {
            $historical = MigrationRetirement::isRetiredHostVersion($attempt->namespace, $attempt->version);
            $checks['开放意图原边界'] = [$attempt->namespace, $this->resolveOriginalBoundary($attempt), $historical];
            $checks['开放意图终态'] = [$attempt->namespace, $this->resolveTerminalBoundary($attempt), $historical];
        } elseif ($shape === MigrationLedger::SHAPE_MISSING) {
            foreach ($this->resolveAppliedBoundaries([]) as $namespace => $version) {
                $checks["账本应用边界 {$namespace}"] = [$namespace, $version, false];
            }
        } elseif ($shape === MigrationLedger::SHAPE_LEGACY) {
            if ($this->catalog->forNamespace('host') !== []) {
                $checks['旧账本接管边界 host'] = ['host', '0001', false];
            }
        } elseif (in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)) {
            foreach ($this->resolveAppliedBoundaries($rows) as $namespace => $version) {
                $checks["账本应用边界 {$namespace}"] = [$namespace, $version, false];
            }
        }

        $problems = [];
        if ($shape === MigrationLedger::SHAPE_UNKNOWN) {
            $problems[] = '主账本形状未知，无法核验结构边界';
        } elseif ($shape === MigrationLedger::SHAPE_LEGACY && $this->ledger->rowCount() !== 0) {
            $problems[] = '旧形账本非空，不能作为空基线接管候选';
        }
        foreach ($checks as $label => [$namespace, $version, $historical]) {
            foreach ($this->collectStructureProblems($namespace, $version, $historical) as $problem) {
                $problems[] = "{$label} {$namespace}/{$version}：{$problem}";
            }
        }

        return array_values(array_unique($problems));
    }

    /** @return list<string> */
    private function collectStructureProblems(string $namespace, string $version, bool $historical = false): array
    {
        try {
            $this->assertStructureAt($namespace, $version, $historical);

            return [];
        } catch (MigrationException $error) {
            return [$error->getMessage()];
        }
    }

    private function resolveOriginalBoundary(MigrationAttempt $attempt): string
    {
        if ($attempt->operation === 'adopt_baseline') {
            return $attempt->version;
        }

        return $attempt->direction === 'up'
            ? $this->previousVersion($attempt->version)
            : $attempt->version;
    }

    private function resolveTerminalBoundary(MigrationAttempt $attempt): string
    {
        return $attempt->direction === 'up'
            ? $attempt->version
            : $this->previousVersion($attempt->version);
    }

    /**
     * @param 'up'|'down' $direction
     * @param array{dialect: string, server_id: string, database: string, schema: string, database_oid: int|string|null, role: string} $target
     */
    private function applyWithIntent(
        MigrationFile $file,
        string $direction,
        string $batchId,
        string $planHash,
        MigrationSchema $schema,
        array $target,
        string $recoveryReference,
    ): int {
        $stepCount = $this->stepCount($file, $direction);
        $filename = $direction === 'up' ? $file->name : (string) $file->downName;
        $checksum = $direction === 'up' ? $file->checksum : $file->downChecksum();
        $attempt = MigrationAttempt::prepared(
            $batchId,
            $file->namespace,
            $file->version,
            $direction,
            'migrate',
            $filename,
            $checksum,
            $file->checksum,
            self::hashCanonical($target),
            $schema->manifestHash(),
            $planHash,
            $recoveryReference,
            $this->actor,
            $stepCount,
            $this->dialect(),
        );
        // 意图插入与 executing 转移都必须先独立提交并确认；任一失败时零条业务 SQL。
        $this->assertNoOuterTransaction();
        $this->journal->insertPrepared($attempt);
        $this->assertAttemptState($attempt, MigrationAttempt::STATE_PREPARED, 0);
        $this->journal->markExecuting($attempt);
        $this->assertAttemptState($attempt, MigrationAttempt::STATE_EXECUTING, 0);
        $this->assertProtectedSession();

        return $this->dialect() === MigrationDialect::Postgres
            ? $this->applyPostgres($file, $direction, $attempt)
            : $this->applyMysql($file, $direction, $attempt);
    }

    /** @param 'up'|'down' $direction */
    private function validateStatementBeforeExecute(string $sql, MigrationFile $file, string $direction): void
    {
        if ($this->statementValidator instanceof \Closure) {
            ($this->statementValidator)($sql, $file, $direction);
        }
    }

    /** @param 'up'|'down' $direction */
    private function applyPostgres(MigrationFile $file, string $direction, MigrationAttempt $attempt): int
    {
        $start = microtime(true);
        $filename = $direction === 'up' ? $file->name : (string) $file->downName;
        $checksum = $direction === 'up' ? $file->checksum : $file->downChecksum();
        $sql = $direction === 'up' ? $file->sql() : $file->downSql();
        $status = $direction === 'up' ? 'applied' : 'rolled_back';
        $protectedTable = $this->protectedDownTable($file, $direction);
        $this->conn->beginTransaction();
        try {
            if ($protectedTable !== null && $this->tableExists($protectedTable)) {
                // 排他锁持续到 DROP TABLE 事务提交，堵死预检之后迟到消费者的时间窗。
                $this->conn->executeStatement('LOCK TABLE ' . $protectedTable . ' IN ACCESS EXCLUSIVE MODE NOWAIT');
                $this->assertTableConsumersAbsent($file->version, $protectedTable);
                $this->assertTableZeroRows($file->version, $protectedTable);
                if ($this->onTableLocked instanceof \Closure) {
                    $this->onTableLocked->__invoke($file->version, $protectedTable);
                }
            }
            if ($file->backfillDirection === $direction) {
                $this->execNative($file->backfillSql());
            }
            $this->validateStatementBeforeExecute($sql, $file, $direction);
            $this->execNative($sql);
            $this->ledger->ensureTable();
            $terminalVersion = $direction === 'up' ? $file->version : $this->previousVersion($file->version);
            $this->assertStructureAt($file->namespace, $terminalVersion);
            $this->assertProtectedSession();
            $elapsed = $this->elapsedMs($start);
            $this->ledger->record($file, $direction, $status, $filename, $checksum, $this->actor, $elapsed);
            $this->journal->closeInTransaction(
                $attempt,
                MigrationAttempt::STATE_EXECUTING,
                0,
                MigrationAttempt::STATE_SUCCEEDED,
                null,
                null,
            );
            $this->assertProtectedSession();
            $this->conn->commit();

            return $elapsed;
        } catch (\Throwable $error) {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            $this->markErrorQuietly($attempt, 'SQL_OR_TERMINAL_COMMIT_UNKNOWN');
            if ($error instanceof MigrationConsistencyException) {
                throw $error;
            }
            throw new MigrationFailedException(
                "迁移 {$filename} 执行失败或提交结果未知，开放意图已保留，禁止自动重放",
                0,
                $error,
            );
        }
    }

    /** @param 'up'|'down' $direction */
    private function applyMysql(MigrationFile $file, string $direction, MigrationAttempt $attempt): int
    {
        $start = microtime(true);
        $filename = $direction === 'up' ? $file->name : (string) $file->downName;
        $checksum = $direction === 'up' ? $file->checksum : $file->downChecksum();
        $sql = $direction === 'up' ? $file->sql() : $file->downSql();
        $status = $direction === 'up' ? 'applied' : 'rolled_back';
        $completed = 0;
        try {
            $isBaseline = $file->namespace === 'host' && $file->version === '0001' && $direction === 'up';
            if (!$isBaseline && !$this->ledger->exists()) {
                $this->ledger->createTable();
                ++$completed;
                $this->journal->confirmStep($attempt, $completed);
            }
            $protectedTable = $this->protectedDownTable($file, $direction);
            $tableLocked = false;
            if ($protectedTable !== null && $this->tableExists($protectedTable)) {
                // MySQL 持有 WRITE 表锁期间复核零会话与零行，并直接执行 DROP TABLE，
                // 保证隔离持续到删表完成；异常路径在 finally 释放表锁。
                $this->conn->executeStatement('LOCK TABLES ' . $protectedTable . ' WRITE');
                $tableLocked = true;
            }
            try {
                if ($tableLocked) {
                    $this->assertTableConsumersAbsent($file->version, $protectedTable);
                    $this->assertTableZeroRows($file->version, $protectedTable);
                    if ($this->onTableLocked instanceof \Closure) {
                        $this->onTableLocked->__invoke($file->version, $protectedTable);
                    }
                }
                if ($file->backfillDirection === $direction) {
                    foreach (SqlStatementSplitter::split($file->backfillSql()) as $backfillStatement) {
                        $this->executeMysqlBackfillStatement($backfillStatement, $attempt, $completed);
                    }
                }
                foreach (SqlStatementSplitter::split($sql) as $statement) {
                    $this->validateStatementBeforeExecute($statement, $file, $direction);
                    if ($this->isMysqlDataStatement($statement)) {
                        $this->executeMysqlBackfillStatement($statement, $attempt, $completed);
                    } else {
                        $this->execNative($statement);
                        $this->assertMysqlNoWarnings();
                        if ($tableLocked) {
                            $this->conn->executeStatement('UNLOCK TABLES');
                            $tableLocked = false;
                        }
                        ++$completed;
                        $this->journal->confirmStep($attempt, $completed);
                    }
                }
            } finally {
                if ($tableLocked) {
                    try {
                        $this->conn->executeStatement('UNLOCK TABLES');
                    } catch (\Throwable) {
                        // 解锁失败不得掩盖原始异常
                    }
                }
            }
            $terminalVersion = $direction === 'up' ? $file->version : $this->previousVersion($file->version);
            if ($isBaseline) {
                // 0001 先核验全部业务终态，再把空旧账本转换成定稿形；MySQL 的转换是
                // 单条原子 ALTER，账本行与结案仍留在最后一个 DML 事务内提交。
                $this->assertStructureAt($file->namespace, $terminalVersion);
                $this->ledger->ensureTable();
                ++$completed;
                $this->journal->confirmStep($attempt, $completed);
            }
            if ($completed !== $attempt->stepCount) {
                throw new MigrationConsistencyException(
                    "迁移 {$filename} 步骤计数不符：计划 {$attempt->stepCount}，实际 {$completed}"
                );
            }
            $this->journal->markSqlDone($attempt);
            if (!$isBaseline) {
                $this->assertStructureAt($file->namespace, $terminalVersion);
            }
            $this->assertProtectedSession();
            $elapsed = $this->elapsedMs($start);
            $this->conn->beginTransaction();
            try {
                $this->ledger->record($file, $direction, $status, $filename, $checksum, $this->actor, $elapsed);
                $this->journal->closeInTransaction(
                    $attempt,
                    MigrationAttempt::STATE_SQL_DONE,
                    $attempt->stepCount,
                    MigrationAttempt::STATE_SUCCEEDED,
                    null,
                    null,
                );
                $this->assertProtectedSession();
                $this->conn->commit();
            } catch (\Throwable $error) {
                if ($this->conn->isTransactionActive()) {
                    $this->conn->rollBack();
                }
                throw $error;
            }

            return $elapsed;
        } catch (\Throwable $error) {
            $this->markErrorQuietly($attempt, 'SQL_OR_CONFIRMATION_UNKNOWN', $completed);
            if ($error instanceof MigrationConsistencyException) {
                throw $error;
            }
            throw new MigrationFailedException(
                self::mysqlFailureMessage('迁移', $filename, ''),
                0,
                $error,
            );
        }
    }

    /** @param 'up'|'down' $direction */
    private function stepCount(MigrationFile $file, string $direction): int
    {
        if ($this->dialect() === MigrationDialect::Postgres) {
            return 1;
        }
        $sql = $direction === 'up' ? $file->sql() : $file->downSql();
        $count = count(SqlStatementSplitter::split($sql));
        if ($file->backfillDirection === $direction) {
            $count += count(SqlStatementSplitter::split($file->backfillSql()));
        }
        $isBaseline = $file->namespace === 'host' && $file->version === '0001';
        if ($isBaseline || !$this->ledger->exists()) {
            ++$count;
        }

        return max(1, $count);
    }

    private function executeMysqlBackfillStatement(string $statement, MigrationAttempt $attempt, int &$completed): void
    {
        $this->conn->beginTransaction();
        try {
            $this->execNative($statement);
            $this->assertMysqlNoWarnings();
            ++$completed;
            $this->journal->confirmStep($attempt, $completed);
            $this->assertProtectedSession();
            $this->conn->commit();
        } catch (\Throwable $error) {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            throw $error;
        }
    }

    private function isMysqlDataStatement(string $statement): bool
    {
        return preg_match('/^\s*UPDATE\s+sand_system_(metric_sample|plugin)\b/i', $statement) === 1;
    }

    private function assertMysqlNoWarnings(): void
    {
        // SHOW WARNINGS 是当前会话警告清单；任何警告都停止后续步骤
        $native = $this->conn->getNativeConnection();
        if (!$native instanceof \PDO) {
            throw new MigrationException('MySQL 迁移警告复核要求 PDO 原生连接');
        }
        $directQuery = $native->getAttribute(\PDO::MYSQL_ATTR_DIRECT_QUERY);
        $restoreDirectQuery = is_bool($directQuery) ? $directQuery : false;
        $native->setAttribute(\PDO::MYSQL_ATTR_DIRECT_QUERY, true);
        $statement = false;
        try {
            $statement = $native->query('SHOW WARNINGS');
        } finally {
            $native->setAttribute(\PDO::MYSQL_ATTR_DIRECT_QUERY, $restoreDirectQuery);
        }
        if (!$statement instanceof \PDOStatement) {
            throw new MigrationException('无法读取 MySQL 迁移会话警告清单');
        }
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($rows !== []) {
            throw new MigrationFailedException('MySQL 迁移语句产生非预期警告，停止后续步骤');
        }
    }

    /** @param list<MigrationFile> $plan */
    private function assertDownPreflight(array $plan): void
    {
        foreach ($plan as $file) {
            if ($file->namespace === 'host' && $file->version === '0004' && $this->tableExists('sand_system_announcement')) {
                $expression = $this->dialect() === MigrationDialect::Mysql ? 'CHAR_LENGTH(level)' : 'length(level)';
                $count = $this->conn->fetchOne(
                    "SELECT COUNT(*) FROM sand_system_announcement WHERE {$expression} > 8"
                );
                if ((is_int($count) || (is_string($count) && ctype_digit($count))) && (int) $count > 0) {
                    throw new MigrationConsistencyException('0004 down 预检失败：存在长度大于 8 的 announcement.level');
                }
            }
            if ($file->namespace === 'host' && $file->version === '0042') {
                $this->assertPluginStatesReversible($plan);
            }
            $protectedTable = $this->protectedDownTable($file, 'down');
            if ($protectedTable !== null && $this->tableExists($protectedTable)) {
                $this->assertTableConsumersAbsent($file->version, $protectedTable);
                $this->assertTableZeroRows($file->version, $protectedTable);
            }
        }
    }

    /**
     * 越过 0042 就回到旧两态结构：只有 installed、uninstalled 和期望启用的 enabled
     * 能逆向表示。desired_state 列只在本批要撤销 0045 时一定存在。
     *
     * @param list<MigrationFile> $plan
     */
    private function assertPluginStatesReversible(array $plan): void
    {
        $condition = "state NOT IN ('installed', 'enabled', 'uninstalled')";
        foreach ($plan as $file) {
            if ($file->version === '0045') {
                $condition .= " OR (state = 'enabled' AND desired_state <> 'enabled')"
                    . " OR (state = 'uninstalled' AND desired_state <> 'disabled')";
            }
        }
        $codes = $this->conn->fetchFirstColumn("SELECT code FROM sand_system_plugin WHERE {$condition} ORDER BY code");
        if ($codes !== []) {
            throw new MigrationConsistencyException(
                '0042 down 预检失败：旧结构无法表示这些插件的状态（先启用或卸载）：'
                . implode(',', array_filter($codes, 'is_string'))
            );
        }
    }

    private function protectedDownTable(MigrationFile $file, string $direction): ?string
    {
        if ($direction !== 'down' || $file->namespace !== 'host') {
            return null;
        }

        return match ($file->version) {
            '0008' => 'sand_system_id_node',
            '0009' => 'sand_system_lock',
            default => null,
        };
    }

    private function assertTableZeroRows(string $version, string $table): void
    {
        $count = $this->conn->fetchOne('SELECT COUNT(*) FROM ' . $table);
        if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
            throw new MigrationConsistencyException("{$version} down 预检失败：无法确认 {$table} 行数为零");
        }
        if ((int) $count > 0) {
            $label = $table === 'sand_system_id_node' ? '节点表存在永久行' : '锁表存在记录行';
            throw new MigrationConsistencyException("{$version} down 预检失败：{$label}");
        }
    }

    private function assertTableConsumersAbsent(string $version, string $table): void
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $this->assertMysqlProcessVisibility($version);
        }

        // 数据库会话关闭在活动列表里消散有毫秒级延迟；真实存活消费者重试后仍会被拒绝。
        // PostgreSQL 自动清理进程不是消费者；类型不可见（NULL）的会话仍按消费者拒绝。
        for ($attempt = 0; $attempt < 10; $attempt++) {
            if ($this->dialect() === MigrationDialect::Mysql) {
                $count = $this->conn->fetchOne(
                    'SELECT COUNT(*) FROM information_schema.PROCESSLIST'
                    . ' WHERE ID <> CONNECTION_ID() AND DB = DATABASE()',
                );
            } else {
                $count = $this->conn->fetchOne(
                    'SELECT COUNT(*) FROM pg_stat_activity'
                    . ' WHERE pid <> pg_backend_pid() AND datname = current_database()'
                    . " AND backend_type IS DISTINCT FROM 'autovacuum worker'",
                );
            }
            if (!is_int($count) && !(is_string($count) && ctype_digit($count))) {
                throw new MigrationConsistencyException("{$version} down 预检失败：无法确认消费者会话隔离状态");
            }
            if ((int) $count === 0) {
                return;
            }
            usleep(50000);
        }

        throw new MigrationConsistencyException("{$version} down 预检失败：仍有活动消费者访问 {$table}");
    }

    /**
     * MySQL 无 PROCESS 权限时 information_schema.PROCESSLIST 只返回当前账号连接，
     * 无法看见其他账号消费者；必须 fail-closed 拒绝，不能误判为消费者已停。
     */
    private function assertMysqlProcessVisibility(string $version): void
    {
        try {
            $grants = $this->conn->fetchFirstColumn('SHOW GRANTS FOR CURRENT_USER()');
        } catch (\Throwable $error) {
            throw new MigrationConsistencyException(
                "{$version} down 预检失败：无法查询 MySQL 权限，不能确认其他账号消费者已停机",
                0,
                $error,
            );
        }
        foreach ($grants as $grant) {
            if (!is_string($grant)) {
                continue;
            }
            if (preg_match('/^GRANT\s+(?:ALL\s+PRIVILEGES|[^;]*\bPROCESS\b[^;]*)\s+ON\s+\*\.\*\s+TO\b/i', $grant) === 1) {
                return;
            }
        }
        throw new MigrationConsistencyException(
            "{$version} down 预检失败：当前 MySQL 账号缺少 PROCESS 权限，无法确认其他账号消费者已停机"
        );
    }

    private function assertLedgerBootstrapAllowed(): void
    {
        $shape = $this->ledger->shape();
        if ($shape === MigrationLedger::SHAPE_UNKNOWN) {
            throw new MigrationConsistencyException('主账本形状未知，拒绝迁移');
        }
        if ($shape === MigrationLedger::SHAPE_LEGACY) {
            throw new MigrationConsistencyException(
                '旧形账本不能由普通 up/down 自动接管；须使用 reconcile --adopt-legacy-baseline 或恢复到可信边界'
            );
        }
    }

    private function assertNoOpenAttempt(): void
    {
        $open = $this->journal->openAttempts();
        if ($open !== []) {
            $ids = array_map(static fn (MigrationAttempt $attempt): string => $attempt->id, $open);
            throw new MigrationConsistencyException(
                '存在未结案迁移意图，普通 up/down 禁止继续：' . implode(',', $ids)
            );
        }
    }

    private function assertLedgerConsistent(): void
    {
        $shape = $this->ledger->shape();
        if ($shape === MigrationLedger::SHAPE_UNKNOWN) {
            throw new MigrationConsistencyException('主账本形状未知，拒绝迁移');
        }
        $rows = in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)
            ? $this->ledger->rows()
            : [];
        $problems = LedgerConsistency::problems($this->catalog->all(), $rows);
        if ($problems !== []) {
            throw new MigrationConsistencyException(LedgerConsistency::guidance($problems));
        }
        if ($shape === MigrationLedger::SHAPE_CURRENT_UPGRADED) {
            foreach ($this->catalog->all() as $file) {
                if ($file->releaseVersion === null) {
                    throw new MigrationConsistencyException(
                        '目标账本要求 release_version NOT NULL，但迁移头缺版本值：' . $file->name
                    );
                }
            }
        }
    }

    private function requireVerifiedSchema(): MigrationSchema
    {
        $schema = $this->loadSchema();
        if (!$schema instanceof MigrationSchema) {
            throw new MigrationConsistencyException('结构清单缺失，迁移运行必须拒绝');
        }
        $problems = $schema->catalogProblems($this->catalog);
        if ($problems !== []) {
            throw new MigrationConsistencyException("结构清单核验失败：\n" . implode("\n", $problems));
        }

        return $schema;
    }

    private function loadSchema(): ?MigrationSchema
    {
        if ($this->schema instanceof MigrationSchema) {
            return $this->schema;
        }
        $files = $this->catalog->all();
        if ($files === []) {
            return null;
        }
        $path = dirname($files[0]->path) . '/schema-contract.json';
        if (!is_file($path)) {
            return null;
        }
        $this->schema = MigrationSchema::fromFile($path, $this->dialect());

        return $this->schema;
    }

    private function assertStructureAt(string $namespace, string $version, bool $historical = false): void
    {
        $schema = $this->requireVerifiedSchema();
        $expected = $historical
            ? $schema->historicalExpectedObjects($namespace, $version)
            : $schema->expectedObjects($namespace, $version);
        $actualAll = MigrationSchema::probeObjects($this->conn, $this->dialect());
        if ($version === '0000' && $namespace === 'host') {
            $this->assertBoundaryObjects($actualAll, []);
        }
        $managedKeys = $historical
            ? $schema->historicalManagedObjectKeys($namespace)
            : $schema->managedObjectKeys($namespace);
        $actual = MigrationSchema::filterRelevantObjects(
            $actualAll,
            $managedKeys,
            $namespace === 'host',
        );
        $differences = MigrationSchema::diff($expected, $actual);
        if ($differences !== []) {
            $paths = array_map(
                static fn (array $difference): string => (string) $difference['path'],
                array_slice($differences, 0, 20),
            );
            throw new MigrationConsistencyException(
                "结构核验失败（{$namespace}/{$version}）：" . implode('; ', $paths)
            );
        }
    }

    /**
     * @param array<string, mixed> $actualAll
     * @param list<string> $allowedKeys
     */
    private function assertBoundaryObjects(array $actualAll, array $allowedKeys): void
    {
        foreach (array_keys($actualAll) as $key) {
            if (!preg_match('/^table:[^.]+\.(sand_system_[a-z0-9_]+)$/', (string) $key, $match)) {
                continue;
            }
            if (in_array($key, $allowedKeys, true)
                || in_array($match[1], [MigrationLedger::TABLE, MigrationJournal::TABLE], true)) {
                continue;
            }
            throw new MigrationConsistencyException('0000 边界存在未登记的宿主对象：' . $key);
        }
    }

    private function abortAttempt(MigrationAttempt $attempt, string $evidence): void
    {
        if (!in_array($attempt->state, [MigrationAttempt::STATE_PREPARED, MigrationAttempt::STATE_EXECUTING, MigrationAttempt::STATE_SQL_DONE], true)) {
            throw new MigrationConsistencyException("迁移意图状态 {$attempt->state} 不允许 abort");
        }
        $beforeVersion = $this->resolveOriginalBoundary($attempt);
        $historical = MigrationRetirement::isRetiredHostVersion($attempt->namespace, $attempt->version);
        $this->assertOriginalLedgerBoundary($attempt);
        $this->assertStructureAt($attempt->namespace, $beforeVersion, $historical);
        $this->assertProtectedSession();
        $this->conn->beginTransaction();
        try {
            $this->journal->closeInTransaction(
                $attempt,
                $attempt->state,
                $attempt->completedSteps,
                MigrationAttempt::STATE_ABORTED,
                $evidence,
                $this->actor,
                $attempt->completedSteps,
            );
            $this->assertProtectedSession();
            $this->conn->commit();
        } catch (\Throwable $error) {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            throw new MigrationConsistencyException('abort 结案提交结果未知，保留开放意图', 0, $error);
        }
    }

    private function finalizeAttempt(MigrationAttempt $attempt, string $evidence): void
    {
        if (!in_array($attempt->state, [MigrationAttempt::STATE_EXECUTING, MigrationAttempt::STATE_SQL_DONE], true)) {
            throw new MigrationConsistencyException("迁移意图状态 {$attempt->state} 不允许 finalize");
        }
        $file = $this->fileForAttempt($attempt);
        $historical = MigrationRetirement::isRetired($file);
        $terminalVersion = $this->resolveTerminalBoundary($attempt);
        $this->assertOriginalLedgerBoundary($attempt);
        $this->assertStructureAt($attempt->namespace, $terminalVersion, $historical);
        if ($attempt->namespace === 'host' && $attempt->version === '0007' && $attempt->completedSteps < $attempt->stepCount) {
            throw new MigrationConsistencyException('0007 缺少 DML 回执，完整结构不能代替缺失的提交证据');
        }
        $isBaseline = $attempt->operation === 'adopt_baseline'
            || ($attempt->namespace === 'host' && $attempt->version === '0001' && $attempt->direction === 'up');
        if ($this->dialect() === MigrationDialect::Postgres && !$isBaseline) {
            throw new MigrationConsistencyException('PostgreSQL 开放意图没有可单独补记账的终态事务证据，禁止 finalize');
        }
        $this->assertProtectedSession();
        if ($this->dialect() === MigrationDialect::Mysql) {
            // MySQL DDL 会隐式提交。finalize 先把单条原子建表/ALTER 做完并复核形状，
            // 最后一个 DML 事务只承担账本行与意图结案，满足两者同事务提交。
            if ($isBaseline && $this->ledger->shape() === MigrationLedger::SHAPE_LEGACY) {
                $this->ledger->upgradeLegacyShape();
            } elseif (!$isBaseline && !$this->ledger->exists()) {
                $this->ledger->createTable();
            }
            if (!in_array($this->ledger->shape(), [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)) {
                throw new MigrationConsistencyException('MySQL 账本 DDL 后形状核验失败，finalize 拒绝结案');
            }
        }
        $this->assertProtectedSession();
        $this->conn->beginTransaction();
        try {
            if ($this->dialect() === MigrationDialect::Postgres) {
                if ($isBaseline && $this->ledger->shape() === MigrationLedger::SHAPE_LEGACY) {
                    $this->ledger->upgradeLegacyShape();
                } elseif (!$isBaseline && !$this->ledger->exists()) {
                    $this->ledger->createTable();
                }
            }
            $filename = $attempt->direction === 'up' ? $file->name : (string) $file->downName;
            $status = $attempt->direction === 'up' ? 'applied' : 'rolled_back';
            $this->ledger->record(
                $file,
                $attempt->direction,
                $status,
                $filename,
                $attempt->checksum,
                $this->actor,
                0,
            );
            $this->journal->closeInTransaction(
                $attempt,
                $attempt->state,
                $attempt->completedSteps,
                MigrationAttempt::STATE_SUCCEEDED,
                $evidence,
                $this->actor,
            );
            $this->assertProtectedSession();
            $this->conn->commit();
        } catch (\Throwable $error) {
            if ($this->conn->isTransactionActive()) {
                $this->conn->rollBack();
            }
            throw new MigrationConsistencyException('finalize 结案提交结果未知，保留开放意图', 0, $error);
        }
    }

    /** @param 'abort'|'finalize' $resolve */
    private function assertTerminalAttemptConsistent(MigrationAttempt $attempt, string $resolve): void
    {
        $expectedState = $resolve === 'abort' ? MigrationAttempt::STATE_ABORTED : MigrationAttempt::STATE_SUCCEEDED;
        if ($attempt->state !== $expectedState) {
            throw new MigrationConsistencyException('已结案迁移意图只能用同一结案动作重查');
        }
        $terminalVersion = $resolve === 'finalize'
            ? $this->resolveTerminalBoundary($attempt)
            : $this->resolveOriginalBoundary($attempt);
        $historical = MigrationRetirement::isRetiredHostVersion($attempt->namespace, $attempt->version);
        $this->assertStructureAt($attempt->namespace, $terminalVersion, $historical);
        if ($resolve === 'abort' && $attempt->operation === 'adopt_baseline') {
            $this->assertOriginalLedgerBoundary($attempt);
        }
        $row = null;
        $shape = $this->ledger->shape();
        $ledgerRows = in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)
            ? $this->ledger->rows()
            : [];
        foreach ($ledgerRows as $ledgerRow) {
            if ($ledgerRow->namespace === $attempt->namespace && $ledgerRow->version === $attempt->version) {
                $row = $ledgerRow;
                break;
            }
        }
        if ($resolve === 'finalize') {
            $expectedStatus = $attempt->direction === 'up' ? 'applied' : 'rolled_back';
            if (!$row instanceof LedgerRow || $row->status !== $expectedStatus || $row->checksum !== $attempt->checksum) {
                throw new MigrationConsistencyException('已结案迁移意图的账本终态与尝试证据不一致');
            }

            return;
        }
        if ($attempt->direction === 'up') {
            if ($row instanceof LedgerRow && $row->status === 'applied') {
                throw new MigrationConsistencyException('已 abort 的 up 尝试却存在 applied 账本行');
            }

            return;
        }
        if (!$row instanceof LedgerRow || $row->status !== 'applied') {
            throw new MigrationConsistencyException('已 abort 的 down 尝试原账本边界不再是 applied');
        }
    }

    /**
     * reconcile 先复核原文件字节摘要、清单摘要、计划摘要、恢复点与原账本边界；
     * 任何一项对不上都保留现场，不用当前目录或目标库反向“学习”证据。
     */
    private function assertAttemptEvidence(MigrationAttempt $attempt): void
    {
        if (!ManualRecoveryPoint::validReference($attempt->recoveryRef)) {
            throw new MigrationConsistencyException('迁移意图绑定的原恢复点引用非法');
        }
        $file = $this->fileForAttempt($attempt);
        $expectedFilename = $attempt->direction === 'up' ? $file->name : (string) $file->downName;
        $expectedChecksum = $attempt->direction === 'up' ? $file->checksum : $file->downChecksum();
        if ($attempt->filename !== $expectedFilename || !hash_equals($expectedChecksum, $attempt->checksum)) {
            throw new MigrationConsistencyException('迁移意图绑定的原文件 checksum 与当前目录不一致');
        }
        if (!hash_equals($file->checksum, $attempt->upChecksum)) {
            throw new MigrationConsistencyException('迁移意图绑定的 up checksum 与当前目录不一致');
        }
        $schema = $this->requireVerifiedSchema();
        // 结构清单随制品向前追加版本；跨制品结案时用意图登记的原清单摘要复核原计划，
        // 终态结构仍按当前审定清单核验。迁移文件本身不可改，逐份 checksum 已在上方比对。
        $target = $this->protectedTarget();
        foreach ($this->candidatePlansForAttempt($attempt) as $plan) {
            if (hash_equals($this->planHash($attempt->direction, $plan, $schema, $target, $attempt->manifestHash), $attempt->planHash)) {
                return;
            }
        }
        throw new MigrationConsistencyException('迁移意图绑定的 plan hash 无法由当前目录、清单与原批次边界复核');
    }

    /**
     * 用同批次已持久化尝试枚举可能的原计划。plan hash 是单向摘要，不能反解 --to；
     * 但版本空间只有四位连续编号，可以枚举所有包含已创建尝试前缀的连续候选并逐一验摘要。
     * 找不到唯一证据时拒绝结案，绝不按当前目录末尾反向猜测。
     * 新批次按当前可执行序列生成（与执行阶段一样跳过退役版本）；完整目录序列仅用于复核
     * 退役规则生效前已持久化的批次，两者都必须与意图里的计划摘要逐字节吻合。
     *
     * @return list<list<MigrationFile>>
     */
    private function candidatePlansForAttempt(MigrationAttempt $attempt): array
    {
        $files = $this->catalog->forNamespace($attempt->namespace);
        $batchVersions = [];
        $selfCount = 0;
        foreach ($this->journal->batchAttempts($attempt->batchId) as $item) {
            if ($item->direction !== $attempt->direction) {
                continue;
            }
            $batchVersions[] = $item->version;
            if ($item->id === $attempt->id) {
                ++$selfCount;
            }
        }
        $uniqueVersions = array_values(array_unique($batchVersions));
        if ($selfCount !== 1 || count($uniqueVersions) !== count($batchVersions)) {
            return [];
        }
        $batchVersions = $uniqueVersions;
        sort($batchVersions, SORT_STRING);
        $lowestBatch = $batchVersions[0];
        $highestBatch = $batchVersions[count($batchVersions) - 1];
        $up = $attempt->direction === 'up';

        $candidates = [];
        foreach ([MigrationRetirement::sequence($files), $files] as $sequence) {
            // 从批次入口沿执行方向逐版延伸，每个覆盖到批次末端的前缀都是一个候选。
            $plan = [];
            foreach ($up ? $sequence : array_reverse($sequence) as $file) {
                if ($up ? $file->version < $lowestBatch : $file->version > $highestBatch) {
                    continue;
                }
                if (!$up && !$file->hasDown()) {
                    break;
                }
                $plan[] = $file;
                if (($up ? $file->version >= $highestBatch : $file->version <= $lowestBatch)
                    && $this->planContainsAttemptPrefix($plan, $batchVersions)) {
                    $candidates[] = $plan;
                }
            }
        }

        return $candidates;
    }

    /**
     * 已持久化尝试必须按执行顺序构成候选计划前缀；否则说明账本/目录已被旁路改动。
     *
     * @param list<MigrationFile> $plan
     * @param list<string> $batchVersions
     */
    private function planContainsAttemptPrefix(array $plan, array $batchVersions): bool
    {
        if (count($plan) < count($batchVersions)) {
            return false;
        }
        $planned = array_map(static fn (MigrationFile $file): string => $file->version, array_slice($plan, 0, count($batchVersions)));
        $expected = $batchVersions;
        if (($plan[0]->version ?? '') < ($plan[count($plan) - 1]->version ?? '')) {
            sort($expected, SORT_STRING);
        } else {
            rsort($expected, SORT_STRING);
        }

        return $planned === $expected;
    }

    private function assertOriginalLedgerBoundary(MigrationAttempt $attempt): void
    {
        if ($attempt->operation === 'adopt_baseline') {
            $shape = $this->ledger->shape();
            if ($shape === MigrationLedger::SHAPE_LEGACY) {
                if ($this->ledger->rowCount() !== 0) {
                    throw new MigrationConsistencyException('基线接管的原账本边界不符：旧账本非空');
                }

                return;
            }
            if (!in_array($shape, [MigrationLedger::SHAPE_CURRENT_CREATED, MigrationLedger::SHAPE_CURRENT_UPGRADED], true)
                || $this->ledger->rowCount() !== 0) {
                throw new MigrationConsistencyException('基线接管的原账本边界不符：账本缺失、未知或非空');
            }

            return;
        }
        $row = null;
        foreach ($this->ledger->rows() as $ledgerRow) {
            if ($ledgerRow->namespace === $attempt->namespace && $ledgerRow->version === $attempt->version) {
                $row = $ledgerRow;
                break;
            }
        }
        if ($attempt->direction === 'up') {
            if ($row instanceof LedgerRow && $row->status === 'applied') {
                throw new MigrationConsistencyException('原账本边界不符：up 版本已存在 applied 行');
            }
        } elseif (!$row instanceof LedgerRow || $row->status !== 'applied') {
            throw new MigrationConsistencyException('原账本边界不符：down 源版本缺少 applied 行');
        }
    }

    private function fileForAttempt(MigrationAttempt $attempt): MigrationFile
    {
        foreach ($this->catalog->forNamespace($attempt->namespace) as $file) {
            if ($file->version === $attempt->version) {
                return $file;
            }
        }
        throw new MigrationConsistencyException("迁移意图 {$attempt->id} 对应文件不在当前目录");
    }

    /**
     * @param 'up'|'down' $direction
     * @param list<MigrationFile> $files
     * @param array<string, mixed> $target
     */
    private function planHash(string $direction, array $files, MigrationSchema $schema, array $target, ?string $manifestHash = null): string
    {
        $items = [];
        foreach ($files as $file) {
            $item = [
                'namespace' => $file->namespace,
                'version' => $file->version,
                'direction' => $direction,
                'up_sha256' => $file->checksum,
                'down_sha256' => $file->hasDown() ? $file->downChecksum() : null,
            ];
            if ($file->hasBackfill()) {
                $item['backfill_sha256'] = $file->backfillChecksum();
            }
            $items[] = $item;
        }

        return self::hashCanonical([
            'dialect' => $this->dialect()->value,
            'target' => $target,
            'manifest' => $manifestHash ?? $schema->manifestHash(),
            'items' => $items,
        ]);
    }

    /** @param array<string, mixed> $value */
    private static function hashCanonical(array $value): string
    {
        $canonical = self::canonicalize($value);
        $json = json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new MigrationException('计划摘要编码失败');
        }

        return hash('sha256', $json);
    }

    /** @return mixed */
    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }


    /**
     * 取锁后立即冻结写目标身份；之后每次发 SQL、记账或结案前都重新核对
     * 原始物理会话、写主状态和锁持有关系。目标身份返回体不含动态写主字段，
     * 但 probeTarget 本身会在不是写主或身份不可确认时直接拒绝。
     */
    private function beginProtectedSession(): void
    {
        $this->assertNoOuterTransaction();
        $this->lock->assertOwnership();
        $this->protectedTarget = MigrationDownPolicy::probeTarget($this->conn, $this->dialect());
        if ($this->dialect() === MigrationDialect::Postgres && $this->protectedTarget['schema'] !== 'public') {
            throw new MigrationConsistencyException('无法使用 PostgreSQL 的 public 模式，请检查迁移账号权限');
        }
    }

    /** @return array{dialect: string, server_id: string, database: string, schema: string, database_oid: int|string|null, role: string} */
    private function protectedTarget(): array
    {
        if ($this->protectedTarget === null) {
            throw new MigrationConsistencyException('迁移写目标尚未绑定到受保护物理会话');
        }

        return $this->protectedTarget;
    }

    private function assertProtectedSession(): void
    {
        if ($this->protectedTarget === null) {
            throw new MigrationConsistencyException('迁移 SQL 或结案只能在已绑定写目标的受保护会话内执行');
        }
        $this->lock->assertOwnership();
        $actual = MigrationDownPolicy::probeTarget($this->conn, $this->dialect());
        if (self::hashCanonical($actual) !== self::hashCanonical($this->protectedTarget)) {
            throw new MigrationConsistencyException('迁移物理目标在会话中发生变化，拒绝继续执行或结案');
        }
    }

    private function assertNoOuterTransaction(): void
    {
        if ($this->conn->isTransactionActive()) {
            throw new MigrationConsistencyException('迁移意图独立提交前已存在外层事务，拒绝继续');
        }
        $native = $this->conn->getNativeConnection();
        if ($native instanceof \PDO && $native->inTransaction()) {
            throw new MigrationConsistencyException('迁移连接已处于原生事务中，拒绝继续');
        }
        if ($native instanceof \PgSql\Connection
            && pg_transaction_status($native) !== PGSQL_TRANSACTION_IDLE) {
            throw new MigrationConsistencyException('迁移连接已处于原生事务中，拒绝继续');
        }
    }

    private function assertAttemptState(MigrationAttempt $attempt, string $state, int $completedSteps): void
    {
        $stored = $this->journal->find($attempt->id);
        if (!$stored instanceof MigrationAttempt
            || $stored->state !== $state
            || $stored->completedSteps !== $completedSteps) {
            throw new MigrationConsistencyException('迁移意图独立提交后的持久状态不可确认，禁止发送迁移 SQL');
        }
    }

    private function assertSupportedPlatform(): void
    {
        $dialect = $this->dialect();
        if ($dialect === MigrationDialect::Postgres) {
            $version = $this->conn->fetchOne("SELECT current_setting('server_version_num')");
            if (!is_int($version) && !(is_string($version) && ctype_digit($version))) {
                throw new MigrationException('无法确认 PostgreSQL server_version_num');
            }
            if ((int) $version < 150000) {
                throw new MigrationException('迁移执行器要求 PostgreSQL 15+');
            }
            // 显式把临时模式放在 public 之后，避免同名临时表遮蔽正式账本。
            $this->conn->executeStatement('SET search_path TO public, pg_temp');
            $this->conn->executeStatement("SET lock_timeout = '5s'");

            return;
        }
        $version = $this->conn->fetchOne('SELECT VERSION()');
        if (!is_string($version) || MigrationDialect::mysqlVersionSupported($version) !== true) {
            throw new MigrationException('迁移执行器要求官方 MySQL 8.4+，MariaDB 或无法确认的版本均拒绝');
        }
        $database = $this->conn->fetchOne('SELECT DATABASE()');
        if (!is_string($database) || $database === '') {
            throw new MigrationException('MySQL 迁移目标必须绑定非空 DATABASE()');
        }
        $this->conn->executeStatement('SET SESSION lock_wait_timeout = 5');
        $this->conn->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
        $autocommit = $this->conn->fetchOne('SELECT @@autocommit');
        if (!self::mysqlSwitchEnabled($autocommit)) {
            throw new MigrationException('MySQL 迁移会话必须启用 autocommit，确保执行意图独立提交');
        }
        $mode = $this->conn->fetchOne('SELECT @@sql_mode');
        if (!is_string($mode)) {
            throw new MigrationException('无法确认 MySQL 迁移会话 sql_mode');
        }
        $enabledModes = array_filter(array_map(
            static fn (string $item): string => strtoupper(trim($item)),
            explode(',', $mode),
        ));
        if (in_array('STRICT_ALL_TABLES', $enabledModes, true)) {
            $enabledModes[] = 'STRICT_TRANS_TABLES';
        }
        $missingModes = array_values(array_diff(MigrationDialect::MYSQL_REQUIRED_SQL_MODES, $enabledModes));
        if ($missingModes !== []) {
            throw new MigrationException(
                'MySQL 迁移会话缺少严格模式开关：' . implode(',', $missingModes)
            );
        }
        $checks = $this->conn->fetchAssociative('SELECT @@foreign_key_checks AS foreign_key_checks, @@unique_checks AS unique_checks');
        if (!is_array($checks)
            || !self::mysqlSwitchEnabled($checks['foreign_key_checks'] ?? null)
            || !self::mysqlSwitchEnabled($checks['unique_checks'] ?? null)) {
            throw new MigrationException('MySQL 迁移会话必须启用 foreign_key_checks 与 unique_checks');
        }
    }


    private static function mysqlSwitchEnabled(mixed $value): bool
    {
        return $value === 1 || $value === '1' || $value === true
            || $value === 'ON' || $value === 'on';
    }

    private function execNative(string $sql): void
    {
        $this->assertProtectedSession();
        $native = $this->conn->getNativeConnection();
        if ($native instanceof \PgSql\Connection) {
            if (@pg_query($native, $sql) === false) {
                throw new MigrationException('迁移 SQL 执行失败');
            }

            return;
        }
        if ($native instanceof \PDO) {
            $native->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $native->exec($sql);

            return;
        }
        throw new MigrationException('迁移执行器要求 pdo_pgsql、pdo_mysql 或 pgsql 连接');
    }

    private function tableExists(string $table): bool
    {
        if ($this->dialect() === MigrationDialect::Mysql) {
            $count = $this->conn->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );

            return $count === 1 || $count === '1';
        }

        return is_string($this->conn->fetchOne('SELECT to_regclass(:name)', ['name' => $table]));
    }

    /**
     * @param list<LedgerRow> $rows
     * @return array<string, true>
     */
    private function appliedKeys(array $rows): array
    {
        $applied = [];
        foreach ($rows as $row) {
            if ($row->status === 'applied') {
                $applied[$row->namespace . "\0" . $row->version] = true;
            }
        }

        return $applied;
    }

    private function previousVersion(string $version): string
    {
        $number = (int) $version;
        if ($number < 1) {
            throw new MigrationException("非法迁移版本：{$version}");
        }

        return str_pad((string) ($number - 1), 4, '0', STR_PAD_LEFT);
    }

    private function markErrorQuietly(MigrationAttempt $attempt, string $errorCode, ?int $expectedProgress = null): void
    {
        try {
            $this->journal->markError($attempt, $errorCode, $expectedProgress);
        } catch (\Throwable) {
            // 原开放行本身就是阻断凭据；写固定错误码失败不得掩盖首个错误
        }
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
    }

    private function elapsedMs(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }
}
