<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Module\Package\PluginMigrationExecutor;
use Sandadmin\Module\Package\PluginPackageManifest;

final class FakeMigrationExecutor implements PluginMigrationExecutor
{
    /** @var list<string> */
    public array $appliedPayloadRoots = [];

    /** @var list<string> 模拟账本里已应用版本 */
    public array $applied = [];

    public bool $open = false;

    /** 迁移提交后、返回前的钩子：模拟账本写坏、并发操作等现场。 */
    public ?\Closure $onApply = null;

    /**
     * @param list<string> $preflightProblems
     * @param list<string> $commits 每次 apply 提交的版本（失败时也已提交）
     */
    public function __construct(
        private readonly array $preflightProblems = [],
        public ?string $applyFailure = null,
        public array $commits = [],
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
        $this->applied = array_values(array_unique(array_merge($this->applied, $this->commits)));
        if ($this->onApply !== null) {
            ($this->onApply)();
        }
        if ($this->applyFailure !== null) {
            throw new \RuntimeException($this->applyFailure);
        }
    }

    /** @return array{applied: list<string>, open: bool} */
    public function ledgerState(string $namespace): array
    {
        return ['applied' => $this->applied, 'open' => $this->open];
    }
}
