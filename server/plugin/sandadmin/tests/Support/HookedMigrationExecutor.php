<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;

/** 真实迁移执行器外面套一层：迁移提交后触发钩子，制造崩溃、并发与写失败现场。 */
final class HookedMigrationExecutor implements PluginMigrationExecutor
{
    public function __construct(
        private readonly PluginMigrationExecutor $inner,
        private readonly \Closure $afterApply,
        private readonly ?\Closure $afterState = null,
    ) {
    }

    /** @return list<string> */
    public function preflight(PluginPackageManifest $manifest): array
    {
        return $this->inner->preflight($manifest);
    }

    public function apply(PluginPackageManifest $manifest, string $payloadRoot, ?string $expectedTarget = null): void
    {
        $this->inner->apply($manifest, $payloadRoot, $expectedTarget);
        ($this->afterApply)();
    }

    /** @return array{applied: list<string>, open: bool, target: string} */
    public function ledgerState(string $namespace, ?\Closure $inspect = null): array
    {
        $state = $this->inner->ledgerState($namespace, $inspect);
        if ($this->afterState !== null) {
            ($this->afterState)($state);
        }

        return $state;
    }
}
