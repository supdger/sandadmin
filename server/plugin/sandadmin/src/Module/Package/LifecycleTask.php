<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 统一生命周期申请单（网页通道登记、CLI 通道登记、唯一执行器串行认领）。
 */
final readonly class LifecycleTask
{
    public const STATE_QUEUED = 'queued';
    public const STATE_RUNNING = 'running';
    public const STATE_SUCCEEDED = 'succeeded';
    public const STATE_FAILED = 'failed';
    public const STATE_RECOVERING = 'recovering';
    public const STATE_CANCELLED = 'cancelled';

    /** @param array<string, mixed> $payload */
    public function __construct(
        public int $id,
        public string $publicId,
        public string $kind,
        public string $targetCode,
        public string $source,
        public string $requestId,
        public string $requestHash,
        public string $actorType,
        public string $actorRef,
        public string $state = self::STATE_QUEUED,
        public ?string $fromVersion = null,
        public ?string $toVersion = null,
        public bool $purgeRequested = false,
        public ?string $stage = null,
        public ?string $stageKey = null,
        public int $progress = 0,
        public bool $rolledBack = false,
        public ?int $fenceToken = null,
        public int $attemptNo = 0,
        public ?string $releaseId = null,
        public ?string $previousReleaseId = null,
        public ?string $migrationBatchId = null,
        public ?string $recoveryRef = null,
        public bool $recoveryRequired = false,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public array $payload = [],
        public ?int $packageFileId = null,
        public ?string $packageSha256 = null,
        public ?string $signatureKeyId = null,
        public ?int $sessionId = null,
        public ?int $authzVersion = null,
        public ?int $approvalId = null,
        public ?int $expectedStateVersion = null,
        public ?string $reason = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->publicId,
            'kind' => $this->kind,
            'target_code' => $this->targetCode,
            'source' => $this->source,
            'request_id' => $this->requestId,
            'request_hash' => $this->requestHash,
            'actor_type' => $this->actorType,
            'actor_ref' => $this->actorRef,
            'state' => $this->state,
            'from_version' => $this->fromVersion,
            'to_version' => $this->toVersion,
            'purge_data' => $this->purgeRequested,
            'stage' => $this->stage,
            'stage_key' => $this->stageKey,
            'progress' => $this->progress,
            'rolled_back' => $this->rolledBack,
            'fence_token' => $this->fenceToken,
            'attempt_no' => $this->attemptNo,
            'release_id' => $this->releaseId,
            'previous_release_id' => $this->previousReleaseId,
            'migration_batch_id' => $this->migrationBatchId,
            'recovery_ref' => $this->recoveryRef,
            'recovery_required' => $this->recoveryRequired,
            'error_code' => $this->errorCode,
            'error_message' => $this->errorMessage,
            'payload' => $this->payload,
            'package_file_id' => $this->packageFileId,
            'package_sha256' => $this->packageSha256,
            'signature_key_id' => $this->signatureKeyId,
            'session_id' => $this->sessionId,
            'authz_version' => $this->authzVersion,
            'approval_id' => $this->approvalId,
            'expected_state_version' => $this->expectedStateVersion,
            'reason' => $this->reason,
        ];
    }
}
