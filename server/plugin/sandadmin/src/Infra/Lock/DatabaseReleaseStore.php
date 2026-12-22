<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * sand_system_plugin 权威 L4 发布切换存储。
 * 版本 CAS、lifecycle fence 上限与插件行更新在同一个租约保护事务连接内完成。
 */
final class DatabaseReleaseStore implements ReleaseSwitchStoreInterface
{
    private readonly LockDialect $dialect;

    public function __construct(
        private readonly Connection $conn,
        private readonly string $targetCode,
    ) {
        if ($targetCode === '' || strlen($targetCode) > 64) {
            throw new \InvalidArgumentException('发布切换 targetCode 不能为空且不能超过 64 字符');
        }
        $this->dialect = LockDialect::fromConnection($conn);
    }

    public function currentReleaseId(): ?string
    {
        $value = $this->conn->executeQuery(
            'SELECT active_release_id FROM sand_system_plugin WHERE code = :target_code',
            ['target_code' => $this->targetCode],
        )->fetchOne();

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function currentFenceToken(): int
    {
        return $this->maxLifecycleFence($this->conn);
    }

    public function compareAndSwitch(
        string $publisherId,
        string $candidateDir,
        ?string $expectedReleaseId,
        string $targetReleaseId,
        int $fenceToken,
        Connection $transaction,
    ): void {
        if ($publisherId === '' || $candidateDir === '' || $targetReleaseId === '' || $fenceToken <= 0) {
            throw new \InvalidArgumentException('发布切换 publisher、candidate、target 与 fence 均必须有效');
        }

        $row = $transaction->executeQuery(
            'SELECT active_release_id FROM sand_system_plugin WHERE code = :target_code FOR UPDATE',
            ['target_code' => $this->targetCode],
        )->fetchAssociative();
        if (!is_array($row)) {
            throw new LockUnavailable('release_conflict', '发布切换目标不存在：' . $this->targetCode);
        }

        $current = is_string($row['active_release_id'] ?? null) ? $row['active_release_id'] : null;
        if ($current !== $expectedReleaseId) {
            throw new LockUnavailable('release_conflict', '预期旧版本不匹配，拒绝覆盖当前发布');
        }

        $maxFence = $this->maxLifecycleFence($transaction);
        if ($fenceToken !== $maxFence) {
            throw new LockUnavailable(
                'stale_fence',
                sprintf('执行 fence(%d) 与申请单登记代次(%d) 不一致，禁止切换发布', $fenceToken, $maxFence),
            );
        }

        $affectedRows = $transaction->executeStatement(
            'UPDATE sand_system_plugin SET active_release_id = :target_release_id, pending_release_id = NULL,'
            . ' state_version = state_version + 1, update_time = ' . $this->dialect->nowExpression()
            . ' WHERE code = :target_code'
            . ' AND COALESCE(active_release_id, \'\') = COALESCE(:expected_release_id, \'\')'
            . ' AND :fence_token = COALESCE(('
            . 'SELECT MAX(fence_token) FROM sand_system_lifecycle_request WHERE target_code = :fence_target_code'
            . '), 0)',
            [
                'target_release_id' => $targetReleaseId,
                'target_code' => $this->targetCode,
                'fence_target_code' => $this->targetCode,
                'expected_release_id' => $expectedReleaseId,
                'fence_token' => $fenceToken,
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('release_conflict', '发布版本/fence 原子条件更新未命中，事务已回滚');
        }
    }

    private function maxLifecycleFence(Connection $conn): int
    {
        $value = $conn->executeQuery(
            'SELECT COALESCE(MAX(fence_token), 0) FROM sand_system_lifecycle_request WHERE target_code = :target_code',
            ['target_code' => $this->targetCode],
        )->fetchOne();
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new LockUnavailable('grant_unknown', '生命周期 fence 上限读取失败：' . $this->targetCode);
        }

        return (int) $value;
    }
}
