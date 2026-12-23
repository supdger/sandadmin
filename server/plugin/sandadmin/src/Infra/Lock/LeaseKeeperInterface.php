<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 独立续租通道契约：长 DDL 阻塞主执行连接时，由独立物理连接或独立维护通道
 * 持续执行续租并上报心跳，避免同步单线程定时器被 DDL 阻塞导致误失权。
 */
interface LeaseKeeperInterface
{
    /**
     * 在主线程执行阻塞操作（如长 DDL）期间保持租约存活。
     * 实现必须在独立连接/独立通道上调用 $renewCallback，完成后返回操作结果。
     *
     * @template T
     * @param callable(): T $blockingWork
     * @param callable(): void $renewTick
     * @return T
     */
    public function runWhileKeeping(callable $blockingWork, callable $renewTick): mixed;
}
