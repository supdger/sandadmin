<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 隔离候选树构建器冻结接口。
 */
interface CandidateBuilderInterface
{
    public function build(ProjectProfile $profile, CandidatePlan $plan): CandidateTree;
}
