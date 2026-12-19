<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;

/** SandAI 业务拒绝；控制器按契约信封渲染，不暴露内部细节。 */
final class AiModuleException extends \Exception
{
    /** @param array<string, list<string>> $fields */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    /** @param array<string, list<string>> $fields */
    public static function invalid(array $fields): self
    {
        return new self(ErrorText::forCode('VALIDATION_FAILED'), 'VALIDATION_FAILED', 422, $fields);
    }

    public static function notFound(?string $message = null): self
    {
        return new self($message ?? ErrorText::forCode('NOT_FOUND'), 'NOT_FOUND', 404);
    }

    public static function denied(): self
    {
        return new self(ErrorText::forCode('PERMISSION_DENIED'), 'PERMISSION_DENIED', 403);
    }

    public static function conflict(string $message): self
    {
        return new self($message, 'STALE_VERSION', 409);
    }
}
