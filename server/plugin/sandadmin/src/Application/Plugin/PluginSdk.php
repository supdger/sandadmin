<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Plugin;

use Sandadmin\Domain\Plugin\HostAuditQueryInterface;
use Sandadmin\Domain\Plugin\HostHealthQueryInterface;
use Sandadmin\Domain\Plugin\HostOrgQueryInterface;
use Sandadmin\Domain\Plugin\HostPermissionProbeInterface;
use Sandadmin\Domain\Plugin\HostTaskQueryInterface;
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
        private HostOrgQueryInterface $orgStats,
        private HostTaskQueryInterface $taskSummary,
        private HostAuditQueryInterface $auditSummary,
        private HostHealthQueryInterface $healthSummary,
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

    public function orgStats(): HostOrgQueryInterface
    {
        return $this->orgStats;
    }

    public function taskSummary(): HostTaskQueryInterface
    {
        return $this->taskSummary;
    }

    public function auditSummary(): HostAuditQueryInterface
    {
        return $this->auditSummary;
    }

    public function healthSummary(): HostHealthQueryInterface
    {
        return $this->healthSummary;
    }

    public function idGenerator(): SnowflakeIdGeneratorInterface
    {
        return $this->idGenerator;
    }
}
