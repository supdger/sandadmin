<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiToolOutcome
{
    public const SUCCEEDED = 'succeeded';
    public const REJECTED = 'rejected';
    public const FAILED = 'failed';

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $output
     */
    private function __construct(
        public string $state,
        public string $tool,
        public array $input,
        public array $output,
        public ?string $errorCode,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $output
     */
    public static function ok(string $tool, array $input, array $output): self
    {
        return new self(self::SUCCEEDED, $tool, $input, $output, null);
    }

    /** @param array<string, mixed> $input */
    public static function reject(string $tool, array $input, string $errorCode): self
    {
        return new self(self::REJECTED, $tool, $input, [], $errorCode);
    }

    /** @param array<string, mixed> $input */
    public static function fail(string $tool, array $input, string $errorCode): self
    {
        return new self(self::FAILED, $tool, $input, [], $errorCode);
    }

    public function succeeded(): bool
    {
        return $this->state === self::SUCCEEDED;
    }
}
