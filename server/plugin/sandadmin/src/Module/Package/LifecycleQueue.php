<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 统一生命周期申请队列契约（覆盖 L0 幂等与 L1 全局单飞）。
 * 网页端与 CLI 均向本队列登记申请，再由 PackageExecutor 唯一串行认领执行。
 */
interface LifecycleQueue
{
    /**
     * 登记申请：
     * - L0：同 request_id 且同 request_hash 返回既有申请；同键异体抛 IDEMPOTENCY_KEY_REUSED；
     * - L1：存在其他 queued/running 申请时直接抛 PLUGIN_BUSY（不排队）。
     *
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        string $kind,
        string $targetCode,
        string $source,
        string $requestId,
        string $requestHash,
        string $actorType,
        string $actorRef,
        array $payload = [],
        ?string $fromVersion = null,
        ?string $toVersion = null,
        bool $purgeRequested = false,
        ?LifecycleRequestBinding $binding = null,
    ): LifecycleTask;

    /** 按 public_id 查询申请（纯只读，严禁任何写副作用）。 */
    public function find(string $publicId): ?LifecycleTask;

    /** 列出当前活跃（queued / running / recovering）申请。 */
    /** @return list<LifecycleTask> */
    public function listActive(): array;

    /** 持新租约时把旧执行器遗留的 running 申请转为待恢复；不结算会一直占住全局单飞。 */
    public function settleInterrupted(int $fenceToken): void;

    /** 恢复确认原申请的结局后补写终态；只处理待恢复的申请，已由更新的 fence 接管时抛失租。 */
    public function closeRecovered(string $publicId, int $fenceToken, bool $committed): void;

    /** 串行认领一条待执行申请（可选指定 publicId），写入 executor_id、fence_token 与递增 attempt_no。 */
    public function claim(string $executorId, int $fenceToken, ?string $publicId = null): ?LifecycleTask;

    /**
     * 更新运行中申请的阶段、进度或关联回执（强制校验 fence_token 防脑裂写）。
     *
     * @param array<string, mixed> $patch
     */
    public function updateProgress(string $publicId, int $fenceToken, array $patch): LifecycleTask;

    /**
     * 标记申请终态（succeeded / failed / recovering），强制校验 fence_token。
     *
     * @param array<string, mixed> $patch
     */
    public function finish(string $publicId, int $fenceToken, string $state, array $patch = []): LifecycleTask;
}
