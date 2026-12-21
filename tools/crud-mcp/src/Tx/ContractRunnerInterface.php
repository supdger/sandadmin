<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

/**
 * 隔离候选树中的受控 contract-build 执行器接口。
 */
interface ContractRunnerInterface
{
    public function run(string $candidateRoot, ?string $hostRepoRoot = null): ContractRunResult;
}
