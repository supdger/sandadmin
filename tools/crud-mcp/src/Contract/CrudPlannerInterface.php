<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * CRUD 变更规划器冻结接口。
 */
interface CrudPlannerInterface
{
    /**
     * @param array<string, mixed> $spec
     */
    public function plan(ProjectProfile $profile, array $spec): CandidatePlan;
}
