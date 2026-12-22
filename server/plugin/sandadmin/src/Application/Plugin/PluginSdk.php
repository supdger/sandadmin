<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\HostAuditSummaryQueryInterface;
use Sandadmin\Domain\Plugin\HostHealthSummaryQueryInterface;
use Sandadmin\Domain\Plugin\HostOrgStatsQueryInterface;
use Sandadmin\Domain\Plugin\HostPermissionProbeInterface;
use Sandadmin\Domain\Plugin\HostTaskSummaryQueryInterface;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Plugin\SnowflakeIdGeneratorInterface;

/**
 * 最小化插件 SDK 门面：聚合全部 controlled_service 接口并只向外暴露稳定契约。
 * 绝不暴露宿主原始 DBAL Connection、BizKernel 或内部执行域实现类。
 */
final readonly class PluginSdk
{
    public function __construct(
        private PluginRuntimeStatusInterface $runtimeStatus,
        private HostPermissionProbeInterface $permissionProbe,
        private HostOrgStatsQueryInterface $orgStats,
        private HostTaskSummaryQueryInterface $taskSummary,
        private HostAuditSummaryQueryInterface $auditSummary,
        private HostHealthSummaryQueryInterface $healthSummary,
        private SnowflakeIdGeneratorInterface $idGenerator,
    ) {
    }

    public function runtimeStatus(): PluginRuntimeStatusInterface
    {
        return $this->runtimeStatus;
    }

    public function permissionProbe(): HostPermissionProbeInterface
    {
        return $this->permissionProbe;
    }

    public function orgStats(): HostOrgStatsQueryInterface
    {
        return $this->orgStats;
    }

    public function taskSummary(): HostTaskSummaryQueryInterface
    {
        return $this->taskSummary;
    }

    public function auditSummary(): HostAuditSummaryQueryInterface
    {
        return $this->auditSummary;
    }

    public function healthSummary(): HostHealthSummaryQueryInterface
    {
        return $this->healthSummary;
    }

    public function idGenerator(): SnowflakeIdGeneratorInterface
    {
        return $this->idGenerator;
    }
}
