<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 原子事务与安全回滚引擎冻结接口。
 */
interface TransactionInterface
{
    public function apply(CandidatePlan $plan, CandidateTree $tree): ApplyResult;

    public function rollback(string $runId): RollbackResult;

    public function recover(string $runId): RunManifest;

    public function loadManifest(string $runId): ?RunManifest;
}
