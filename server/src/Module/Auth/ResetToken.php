<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;

/** 一次性重置令牌：256 位随机数，明文只在请求内存和邮件正文中出现。 */
final class ResetToken
{
    private function __construct(public readonly string $plainText)
    {
        if (preg_match('/^[0-9a-f]{64}$/', $plainText) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('reset_token_invalid'));
        }
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(32)));
    }

    public static function fromPlainText(string $plainText): self
    {
        return new self(trim($plainText));
    }

    public function hash(): string
    {
        return hash('sha256', $this->plainText);
    }
}
