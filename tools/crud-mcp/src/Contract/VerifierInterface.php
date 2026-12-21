<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 变更验证器冻结接口。
 */
interface VerifierInterface
{
    /**
     * @param list<string> $checks
     */
    public function verify(ProjectProfile $profile, RunManifest $manifest, array $checks = []): VerificationReport;
}
