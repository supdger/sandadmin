<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

/**
 * SafeFs 拒绝/失败出口。reason 是大写蛇形稳定错误码，供调用方映射进
 * 契约错误信封或 CLI 报告；message 是运维诊断，不进用户可见文案。
 */
final class SafeFsException extends \RuntimeException
{
    public const OUTSIDE_ROOT = 'SAFEFS_OUTSIDE_ROOT';
    public const TRAVERSAL = 'SAFEFS_TRAVERSAL';
    public const SYMLINK = 'SAFEFS_SYMLINK';
    public const ENCODING_BYPASS = 'SAFEFS_ENCODING_BYPASS';
    public const WRITE_FAILED = 'SAFEFS_WRITE_FAILED';
    public const READ_FAILED = 'SAFEFS_READ_FAILED';
    public const MOVE_FAILED = 'SAFEFS_MOVE_FAILED';
    public const REMOVE_FAILED = 'SAFEFS_REMOVE_FAILED';
    public const MKDIR_FAILED = 'SAFEFS_MKDIR_FAILED';
    public const ROOT_INVALID = 'SAFEFS_ROOT_INVALID';
    public const SIZE_EXCEEDED = 'SAFEFS_SIZE_EXCEEDED';

    private function __construct(
        public readonly string $reason,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function of(string $reason, string $message, ?\Throwable $previous = null): self
    {
        return new self($reason, $message, $previous);
    }
}
