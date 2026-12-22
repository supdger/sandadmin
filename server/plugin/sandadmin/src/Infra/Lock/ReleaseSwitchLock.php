<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

use Doctrine\DBAL\Connection;

/**
 * L4 发布切换锁：单一发布者身份、独占候选目录检查、预期旧版本 CAS 与 fence 校验。
 * 发布切换和当前执行租约复核必须在同一数据库临界区内完成；严禁先独立验租、释放行锁后再切换。
 */
final class ReleaseSwitchLock
{
    public function __construct(
        private readonly ReleaseSwitchStoreInterface $store,
        private readonly LeaseBackendInterface $leaseBackend,
        private readonly string $publisherId,
        private readonly string $publicAssemblyDir,
    ) {
        if ($publisherId === '') {
            throw new \InvalidArgumentException('publisherId 不能为空');
        }
        if ($publicAssemblyDir === '') {
            throw new \InvalidArgumentException('publicAssemblyDir 不能为空');
        }
    }

    public function publisherId(): string
    {
        return $this->publisherId;
    }

    /**
     * 校验独占候选目录，并在租约行锁仍持有的事务内执行单发布者版本/fence 条件切换。
     *
     * @throws LockUnavailable
     */
    public function activate(
        DatabaseLease $lease,
        string $candidateDir,
        ?string $expectedReleaseId,
        string $targetReleaseId,
    ): void {
        if ($targetReleaseId === '') {
            throw new \InvalidArgumentException('targetReleaseId 不能为空');
        }
        $this->assertIsolatedCandidate($candidateDir);

        $this->leaseBackend->runInTransaction(
            $lease,
            function (Connection $transaction) use ($candidateDir, $expectedReleaseId, $targetReleaseId, $lease): void {
                $this->store->compareAndSwitch(
                    $this->publisherId,
                    $candidateDir,
                    $expectedReleaseId,
                    $targetReleaseId,
                    $lease->fenceToken(),
                    $transaction,
                );
            },
        );
    }

    /** 禁止直接写公开装配目录或含路径穿越的候选目录。 */
    private function assertIsolatedCandidate(string $candidateDir): void
    {
        if ($candidateDir === '' || str_contains($candidateDir, '..')) {
            throw new LockUnavailable('invalid_candidate_dir', '候选装配目录非法：' . $candidateDir);
        }
        $normalizedCandidate = rtrim($candidateDir, '/');
        $normalizedPublic = rtrim($this->publicAssemblyDir, '/');
        if ($normalizedCandidate === $normalizedPublic) {
            throw new LockUnavailable(
                'shared_assembly_forbidden',
                '禁止在公开装配目录直接生成或覆盖制品，必须使用独占版本化候选目录',
            );
        }
    }
}
