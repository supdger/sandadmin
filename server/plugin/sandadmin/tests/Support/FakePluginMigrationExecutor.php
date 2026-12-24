<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;

final class FakePluginMigrationExecutor implements PluginMigrationExecutor
{
    /** @var list<string> */
    public array $appliedPayloadRoots = [];

    /** @param list<string> $preflightProblems */
    public function __construct(
        private readonly array $preflightProblems = [],
        private readonly ?string $applyFailure = null,
    ) {
    }

    /** @return list<string> */
    public function preflight(PluginPackageManifest $manifest): array
    {
        return $this->preflightProblems;
    }

    public function apply(PluginPackageManifest $manifest, string $payloadRoot): void
    {
        $this->appliedPayloadRoots[] = $payloadRoot;
        if ($this->applyFailure !== null) {
            throw new \RuntimeException($this->applyFailure);
        }
    }
}
