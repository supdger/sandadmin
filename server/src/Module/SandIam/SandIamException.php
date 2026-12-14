<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

use Sandadmin\Application\Error\ErrorText;

/** SandIAM 业务拒绝；对外只暴露 OAuth 错误类名与安全文案。 */
final class SandIamException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $oauthError,
        string $message,
        public readonly ?string $redirectUri = null,
        public readonly ?string $state = null,
    ) {
        parent::__construct($message);
    }

    public static function invalidRequest(?string $message = null): self
    {
        return new self(400, 'invalid_request', $message ?? ErrorText::detail('iam_invalid_request'));
    }

    public static function invalidClient(): self
    {
        return new self(401, 'invalid_client', ErrorText::detail('iam_invalid_client'));
    }

    public static function invalidGrant(?string $message = null): self
    {
        return new self(400, 'invalid_grant', $message ?? ErrorText::detail('iam_invalid_grant'));
    }

    public static function invalidScope(?string $message = null, ?string $redirectUri = null, ?string $state = null): self
    {
        return new self(400, 'invalid_scope', $message ?? ErrorText::detail('iam_scope_invalid'), $redirectUri, $state);
    }

    public static function insufficientScope(?string $message = null): self
    {
        return new self(403, 'insufficient_scope', $message ?? ErrorText::detail('iam_scope_insufficient'));
    }

    public static function invalidToken(?string $message = null): self
    {
        return new self(401, 'invalid_token', $message ?? ErrorText::detail('iam_unauthenticated'));
    }

    public static function unauthorized(?string $message = null): self
    {
        return new self(401, 'unauthorized', $message ?? ErrorText::detail('iam_unauthenticated'));
    }

    public static function forbidden(?string $message = null): self
    {
        return new self(403, 'forbidden', $message ?? ErrorText::detail('iam_forbidden'));
    }

    public static function conflict(string $message): self
    {
        return new self(409, 'conflict', $message);
    }
}
