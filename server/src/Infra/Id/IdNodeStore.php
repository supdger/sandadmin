<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 节点登记仓储端口。生产实现持有 DBAL；测试 fake 用同一契约做确定性故障注入。 */
interface IdNodeStore
{
    public function readNode(int $nodeId): ?IdNodeRow;

    /** @return array<int, IdNodeRow> node_id 升序 */
    public function listRange(int $start, int $end): array;

    /** @throws IdNodeWriteException 写失败或提交结果不明 */
    public function acquire(IdNodeOccupy $occupy): IdNodeWrite;

    /** @throws IdNodeWriteException 写失败或提交结果不明 */
    public function renew(IdNodeOccupy $occupy): IdNodeWrite;

    /** @throws IdNodeWriteException 写失败或提交结果不明 */
    public function release(IdNodeOccupy $occupy): IdNodeWrite;

    /** @throws IdNodeWriteException 登记冲突或写失败 */
    public function registerRange(int $start, int $end, string $deploymentKey, string $allocationMode): void;

    /** @param array<int, int|null> $untilByNode 全号段见证上界；null 表示经证明从未使用，恢复只增不减 */
    public function restoreRange(array $untilByNode, string $deploymentKey, string $allocationMode): void;

    public function sampleClock(): IdClockSample;

    public function targetIdentity(): IdNodeTarget;

    public function sessionIdentity(): string;

    public function isWritePrimary(): bool;

    /** 宿主账本是否证明指定 4 位迁移版本已按 up/applied 完成。 */
    public function migrationApplied(string $version): bool;
}
