<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 供应商适配器归一化后的失败；不得把密钥、完整请求体或上游原文带进 message。 */
final class AiProviderException extends \RuntimeException
{
    public const TIMEOUT = 'timeout';
    public const TRANSPORT = 'transport';
    public const RATE_LIMITED = 'rate_limited';
    public const PROVIDER = 'provider';
    public const CONTRACT = 'contract';
    public const UNSUPPORTED = 'unsupported';

    private const KINDS = [
        self::TIMEOUT,
        self::TRANSPORT,
        self::RATE_LIMITED,
        self::PROVIDER,
        self::CONTRACT,
        self::UNSUPPORTED,
    ];

    public function __construct(
        string $message,
        private readonly string $failureKind,
        ?\Throwable $previous = null,
    ) {
        if (!in_array($failureKind, self::KINDS, true)) {
            throw new \InvalidArgumentException('未知供应商失败类型');
        }
        parent::__construct($message, 0, $previous);
    }

    public function failureKind(): string
    {
        return $this->failureKind;
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return self::KINDS;
    }
}
