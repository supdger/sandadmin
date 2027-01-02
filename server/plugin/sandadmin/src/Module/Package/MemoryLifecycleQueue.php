<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 内存版统一申请队列：完整执行 L0 幂等校验、L1 全局单飞互斥与 fence_token 防脑裂更新。
 */
final class MemoryLifecycleQueue implements LifecycleQueue
{
    /** @var array<string, LifecycleTask> publicId => job */
    private array $tasks = [];

    /** @var array<string, string> requestId => publicId */
    private array $byRequestId = [];

    private int $nextId = 0;

    /** @param array<string, mixed> $payload */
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
    ): LifecycleTask {
        if (isset($this->byRequestId[$requestId])) {
            $existing = $this->tasks[$this->byRequestId[$requestId]];
            if (!hash_equals($existing->requestHash, $requestHash)) {
                throw new LifecycleException(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, 'enqueue', [$requestId]);
            }

            return $existing;
        }
        foreach ($this->tasks as $existing) {
            if ($existing->state === LifecycleTask::STATE_QUEUED || $existing->state === LifecycleTask::STATE_RUNNING) {
                throw new LifecycleException(ErrorCodeRegistry::PLUGIN_BUSY, 'enqueue', [$existing->publicId]);
            }
        }
        $this->nextId++;
        $publicId = self::uuidV4();
        $task = new LifecycleTask(
            id: $this->nextId,
            publicId: $publicId,
            kind: $kind,
            targetCode: $targetCode,
            source: $source,
            requestId: $requestId,
            requestHash: $requestHash,
            actorType: $actorType,
            actorRef: $actorRef,
            state: LifecycleTask::STATE_QUEUED,
            fromVersion: $fromVersion,
            toVersion: $toVersion,
            purgeRequested: $purgeRequested,
            payload: $payload,
            packageSha256: is_string($payload['package_sha256'] ?? null) ? $payload['package_sha256'] : null,
            signatureKeyId: is_string($payload['signature_key_id'] ?? null) ? $payload['signature_key_id'] : null,
            sessionId: $binding?->sessionId,
            authzVersion: $binding?->authzVersion,
            approvalId: $binding?->approvalId,
            expectedStateVersion: $binding?->expectedStateVersion,
            reason: $binding?->reason,
        );
        $this->tasks[$publicId] = $task;
        $this->byRequestId[$requestId] = $publicId;

        return $task;
    }

    public function find(string $publicId): ?LifecycleTask
    {
        return $this->tasks[$publicId] ?? null;
    }

    /** @return list<LifecycleTask> */
    public function listActive(): array
    {
        $items = [];
        foreach ($this->tasks as $task) {
            if (in_array($task->state, [LifecycleTask::STATE_QUEUED, LifecycleTask::STATE_RUNNING, LifecycleTask::STATE_RECOVERING], true)) {
                $items[] = $task;
            }
        }

        return $items;
    }

    public function settleInterrupted(int $fenceToken): void
    {
        foreach ($this->tasks as $key => $task) {
            if ($task->state === LifecycleTask::STATE_RUNNING && ($task->fenceToken ?? 0) < $fenceToken) {
                $this->tasks[$key] = $this->withPatch($task, [
                    'state' => LifecycleTask::STATE_RECOVERING,
                    'fence_token' => $fenceToken,
                    'recovery_required' => true,
                    'error_code' => ErrorCodeRegistry::PLUGIN_RECOVERY_REQUIRED,
                ]);
            }
        }
    }

    public function closeRecovered(string $publicId, int $fenceToken, bool $committed): void
    {
        $task = $this->tasks[$publicId] ?? null;
        if ($task === null || ($task->state !== LifecycleTask::STATE_RECOVERING && !($task->state === LifecycleTask::STATE_FAILED && $task->recoveryRequired))) {
            return;
        }
        if (($task->fenceToken ?? 0) > $fenceToken) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'recover', [$publicId]);
        }
        $this->tasks[$publicId] = $this->withPatch($task, [
            'state' => $committed ? LifecycleTask::STATE_SUCCEEDED : LifecycleTask::STATE_FAILED,
            'fence_token' => $fenceToken,
            'progress' => $committed ? 100 : 0,
            'rolled_back' => !$committed,
            'recovery_required' => false,
            'error_code' => $committed ? null : $task->errorCode,
            'error_message' => $committed ? null : $task->errorMessage,
        ]);
    }

    public function claim(string $executorId, int $fenceToken, ?string $publicId = null): ?LifecycleTask
    {
        foreach ($this->tasks as $key => $task) {
            if ($publicId !== null && $key !== $publicId) {
                continue;
            }
            if ($task->state !== LifecycleTask::STATE_QUEUED) {
                continue;
            }
            $claimed = $this->withPatch($task, [
                'state' => LifecycleTask::STATE_RUNNING,
                'fence_token' => $fenceToken,
                'attempt_no' => $task->attemptNo + 1,
                'stage' => 'claimed:' . $executorId,
            ]);
            $this->tasks[$key] = $claimed;

            return $claimed;
        }

        return null;
    }

    /** @param array<string, mixed> $patch */
    public function updateProgress(string $publicId, int $fenceToken, array $patch): LifecycleTask
    {
        $task = $this->tasks[$publicId] ?? null;
        if ($task === null) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_REQUEST_NOT_FOUND, 'progress', [$publicId]);
        }
        if ($task->fenceToken !== null && $task->fenceToken !== $fenceToken) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'progress', [$publicId]);
        }
        $next = $this->withPatch($task, $patch);
        $this->tasks[$publicId] = $next;

        return $next;
    }

    /** @param array<string, mixed> $patch */
    public function finish(string $publicId, int $fenceToken, string $state, array $patch = []): LifecycleTask
    {
        $patch['state'] = $state;

        return $this->updateProgress($publicId, $fenceToken, $patch);
    }

    /** @param array<string, mixed> $patch */
    private function withPatch(LifecycleTask $task, array $patch): LifecycleTask
    {
        return new LifecycleTask(
            id: $task->id,
            publicId: $task->publicId,
            kind: $task->kind,
            targetCode: $task->targetCode,
            source: $task->source,
            requestId: $task->requestId,
            requestHash: $task->requestHash,
            actorType: $task->actorType,
            actorRef: $task->actorRef,
            state: is_string($patch['state'] ?? null) ? $patch['state'] : $task->state,
            fromVersion: array_key_exists('from_version', $patch)
                ? (is_string($patch['from_version']) ? $patch['from_version'] : null)
                : $task->fromVersion,
            toVersion: array_key_exists('to_version', $patch)
                ? (is_string($patch['to_version']) ? $patch['to_version'] : null)
                : $task->toVersion,
            purgeRequested: $task->purgeRequested,
            stage: array_key_exists('stage', $patch)
                ? (is_string($patch['stage']) ? $patch['stage'] : null)
                : $task->stage,
            stageKey: array_key_exists('stage_key', $patch)
                ? (is_string($patch['stage_key']) ? $patch['stage_key'] : null)
                : $task->stageKey,
            progress: is_int($patch['progress'] ?? null) ? $patch['progress'] : $task->progress,
            rolledBack: is_bool($patch['rolled_back'] ?? null) ? $patch['rolled_back'] : $task->rolledBack,
            fenceToken: is_int($patch['fence_token'] ?? null) ? $patch['fence_token'] : $task->fenceToken,
            attemptNo: is_int($patch['attempt_no'] ?? null) ? $patch['attempt_no'] : $task->attemptNo,
            releaseId: array_key_exists('release_id', $patch)
                ? (is_string($patch['release_id']) ? $patch['release_id'] : null)
                : $task->releaseId,
            previousReleaseId: array_key_exists('previous_release_id', $patch)
                ? (is_string($patch['previous_release_id']) ? $patch['previous_release_id'] : null)
                : $task->previousReleaseId,
            migrationBatchId: array_key_exists('migration_batch_id', $patch)
                ? (is_string($patch['migration_batch_id']) ? $patch['migration_batch_id'] : null)
                : $task->migrationBatchId,
            recoveryRef: array_key_exists('recovery_ref', $patch)
                ? (is_string($patch['recovery_ref']) ? $patch['recovery_ref'] : null)
                : $task->recoveryRef,
            recoveryRequired: is_bool($patch['recovery_required'] ?? null) ? $patch['recovery_required'] : $task->recoveryRequired,
            errorCode: array_key_exists('error_code', $patch)
                ? (is_string($patch['error_code']) ? $patch['error_code'] : null)
                : $task->errorCode,
            errorMessage: array_key_exists('error_message', $patch)
                ? (is_string($patch['error_message']) ? $patch['error_message'] : null)
                : $task->errorMessage,
            payload: $task->payload,
            packageFileId: $task->packageFileId,
            packageSha256: $task->packageSha256,
            signatureKeyId: $task->signatureKeyId,
            sessionId: $task->sessionId,
            authzVersion: $task->authzVersion,
            approvalId: $task->approvalId,
            expectedStateVersion: $task->expectedStateVersion,
            reason: $task->reason,
        );
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
