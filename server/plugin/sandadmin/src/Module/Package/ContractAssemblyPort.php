<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 默认装配端口实现：对接 ContractBuild::collectPlugins 并在内存/指针中记录代次切换。
 * N05 完整不可变目录发布器合入后可直接通过 AssemblyPort 注入替换。
 */
final class ContractAssemblyPort implements AssemblyPort
{
    private ?string $activeRelease = null;

    private ?string $pendingRelease = null;

    private ?string $pendingSha = null;

    /** 本次操作已把候选产物写进宿主的仓库；回滚时要按恢复后的目录重收 */
    private ?string $collectedRepo = null;

    public function __construct(?string $initialRelease = null, private readonly ?string $pluginRoot = null)
    {
        $this->activeRelease = $initialRelease;
    }

    public function currentReleaseId(): ?string
    {
        return $this->activeRelease;
    }

    public function sealCurrent(string $repoRoot): void
    {
        // 不参与宿主启动，没有可固定的代次
        $this->collectedRepo = null;
    }

    public function buildCandidate(string $repoRoot): AssemblyReceipt
    {
        if (!is_file($repoRoot . '/contract/openapi.yaml')) {
            return new AssemblyReceipt(
                succeeded: false,
                previousReleaseId: $this->activeRelease,
                problems: ['openapi.yaml missing'],
                errorCode: ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED,
            );
        }
        $report = ContractBuild::collectPlugins($repoRoot, $this->pluginRoot);
        if ($report['result'] !== 'ok') {
            $problems = array_merge($report['problems'], $report['conflicts']);

            return new AssemblyReceipt(
                succeeded: false,
                previousReleaseId: $this->activeRelease,
                problems: $problems,
                errorCode: $report['conflicts'] !== []
                    ? ErrorCodeRegistry::PLUGIN_CONTRACT_CONFLICT
                    : ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED,
            );
        }
        $this->collectedRepo = $repoRoot;
        $digest = hash('sha256', (string) json_encode($report, JSON_UNESCAPED_SLASHES));
        $releaseId = 'rel-' . substr($digest, 0, 16);
        $this->pendingRelease = $releaseId;
        $this->pendingSha = $digest;

        return new AssemblyReceipt(
            succeeded: true,
            releaseId: $releaseId,
            previousReleaseId: $this->activeRelease,
            manifestSha256: $digest,
            activated: false,
        );
    }

    public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt
    {
        if ($this->activeRelease !== $expectedPrevious) {
            return new AssemblyReceipt(
                succeeded: false,
                releaseId: $releaseId,
                previousReleaseId: $this->activeRelease,
                problems: ['assembly release mismatch'],
                errorCode: ErrorCodeRegistry::ASSEMBLY_MISMATCH,
            );
        }
        if ($this->pendingRelease !== null && $this->pendingRelease !== $releaseId) {
            return new AssemblyReceipt(
                succeeded: false,
                releaseId: $releaseId,
                previousReleaseId: $this->activeRelease,
                problems: ['assembly candidate mismatch'],
                errorCode: ErrorCodeRegistry::ASSEMBLY_INTEGRITY_FAILED,
            );
        }
        $previous = $this->activeRelease;
        $this->activeRelease = $releaseId;
        $this->pendingRelease = null;

        return new AssemblyReceipt(
            succeeded: true,
            releaseId: $releaseId,
            previousReleaseId: $previous,
            manifestSha256: $this->pendingSha,
            activated: true,
        );
    }

    public function rollbackTo(?string $previousReleaseId): AssemblyReceipt
    {
        $this->activeRelease = $previousReleaseId;
        $this->pendingRelease = null;
        $problems = [];
        if ($this->collectedRepo !== null) {
            $report = ContractBuild::collectPlugins($this->collectedRepo, $this->pluginRoot);
            $problems = array_merge($report['problems'], $report['conflicts']);
        }

        return new AssemblyReceipt(
            succeeded: $problems === [],
            releaseId: $previousReleaseId,
            previousReleaseId: $previousReleaseId,
            activated: true,
            problems: $problems,
        );
    }

    public function verifyCurrent(string $repoRoot): array
    {
        $report = ContractBuild::check($repoRoot, $this->pluginRoot);

        return array_merge($report['problems'], $report['mismatches']);
    }
}
