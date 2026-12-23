<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\MigrationDialect;

/**
 * 迁移锁协作接口（L3）：通过冻结接口与 N02 拥有的 MigrationLock 协作，
 * 严禁修改 MigrationLock.php，也不允许绕过固定物理会话持有权复核。
 */
interface MigrationGateInterface
{
    /** 目标库唯一标识（用于多目标字典序加锁校验）。 */
    public function targetIdentity(): string;

    /** 由固定物理会话直接判定的数据库方言；调用方传入的方言一律不作为授权依据。 */
    public function dialect(): MigrationDialect;

    /** 获取目标库迁移锁（非阻塞，不排队）。 */
    public function acquire(): void;

    /** 复核原始物理会话仍持有该迁移锁；重连换代必须失败。 */
    public function assertOwnership(): void;

    /**
     * 在持有锁的同一物理连接上执行迁移 DDL/查询。
     * 实现方必须把原固定连接传给回调，禁止让调用方另开连接执行 DDL。
     *
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    public function executeOnLockedConnection(callable $work): mixed;

    /** 释放目标库迁移锁并弃用固定物理会话。 */
    public function release(): void;

    /** 当前门禁是否认为该迁移锁处于持有状态。 */
    public function isHeld(): bool;
}
