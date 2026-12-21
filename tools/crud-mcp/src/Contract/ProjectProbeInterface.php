<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 项目结构与基线探测器冻结接口。
 */
interface ProjectProbeInterface
{
    public function inspect(string $repoRoot): ProjectProfile;
}
