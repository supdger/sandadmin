<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * L4 发布切换锁：单一发布者身份、独占候选目录检查、预期旧版本 CAS 与 fence 校验。
 * 严禁多个执行器直接写入同一套公开装配目录，也严禁失权旧执行器激活制品。
 */
final class ReleaseSwitchLock
{
    public function __construct(
        private readonly ReleaseSwitchStoreInterface $store,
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
     * 校验独占候选目录并执行单发布者版本条件切换。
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

        $currentFence = $this->store->currentFenceToken();
        if ($lease->fenceToken() < $currentFence) {
            throw new LockUnavailable(
                'stale_fence',
                sprintf(
                    '旧执行器 fence(%d) 落后于已激活代次(%d)，禁止激活制品 %s',
                    $lease->fenceToken(),
                    $currentFence,
                    $targetReleaseId,
                ),
            );
        }

        $this->store->compareAndSwitch(
            $this->publisherId,
            $candidateDir,
            $expectedReleaseId,
            $targetReleaseId,
            $lease->fenceToken(),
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
