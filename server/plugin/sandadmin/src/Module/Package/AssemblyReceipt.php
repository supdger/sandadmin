<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * N05 不可变 assembly 候选构建与原子激活回执。
 */
final readonly class AssemblyReceipt
{
    /** @param list<string> $problems */
    public function __construct(
        public bool $succeeded,
        public ?string $releaseId = null,
        public ?string $previousReleaseId = null,
        public ?string $manifestSha256 = null,
        public bool $activated = false,
        public array $problems = [],
        public ?string $errorCode = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'succeeded' => $this->succeeded,
            'release_id' => $this->releaseId,
            'previous_release_id' => $this->previousReleaseId,
            'manifest_sha256' => $this->manifestSha256,
            'activated' => $this->activated,
            'problems' => $this->problems,
            'error_code' => $this->errorCode,
        ];
    }
}
