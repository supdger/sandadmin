<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\LeaseWindow;

/** 启动装配测试命令：按调用方传入节点生成内存许可，不触网触库。 */
final class FakeNodeCommand extends IdNodeCommand
{
    /** @var list<int> */
    public array $acquired = [];

    public bool $available = true;

    public int $admissionChecks = 0;

    public function __construct()
    {
    }

    public function acquire(int $nodeId): LeaseWindow
    {
        $this->acquired[] = $nodeId;

        return IdTestFactory::window($nodeId);
    }

    public function acquireAvailable(): ?LeaseWindow
    {
        return $this->available ? IdTestFactory::window() : null;
    }

    public function renew(LeaseWindow $window): LeaseWindow
    {
        return $window;
    }

    public function release(LeaseWindow $window): void
    {
    }

    public function assertProductionAdmission(): void
    {
        $this->admissionChecks++;
    }

    public function recover(string $evidence): void
    {
    }
}
