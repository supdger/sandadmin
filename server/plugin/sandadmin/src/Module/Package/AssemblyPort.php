<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * N05 不可变 assembly 原子装配与发布端口：
 * 候选目录生成 -> 完整性校验 -> 核对 expectedPreviousReleaseId 后原子切换激活指针。
 */
interface AssemblyPort
{
    /** 当前已激活的 assembly release_id；尚未启用不可变 assembly 时返回 null。 */
    public function currentReleaseId(): ?string;

    /**
     * 动任何插件目录之前调用：确保宿主启动有一个完整的已提交代次可读，
     * 之后的文件替换与发布无论停在哪一步都不影响宿主重启。
     */
    public function sealCurrent(string $repoRoot): void;

    /** 构建并校验候选不可变 assembly，不修改线上激活指针。 */
    public function buildCandidate(string $repoRoot): AssemblyReceipt;

    /** 校验 expectedPreviousReleaseId 与当前激活代次一致后原子切换激活指针。 */
    public function activate(string $releaseId, ?string $expectedPrevious): AssemblyReceipt;

    /** 插件目录恢复后调用：切回上一版不可变 assembly。 */
    public function rollbackTo(?string $previousReleaseId): AssemblyReceipt;

    /**
     * 当前激活代次是否仍与契约和插件目录现状一致，启用插件前核对。
     *
     * @return list<string> 对不上的产物或原因；空表示一致
     */
    public function verifyCurrent(string $repoRoot): array;
}
