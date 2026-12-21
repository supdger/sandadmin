<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/** 安装向导业务拒绝：只携带可给使用者看的中文提示和字段错误。 */
final class SetupException extends \RuntimeException
{
    /**
     * @param array<string, list<string>> $fields
     */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @param array<string, list<string>> $fields
     */
    public static function validation(array $fields): self
    {
        return new self(ErrorText::detail('setup_validation_failed'), ErrorCodeRegistry::VALIDATION_FAILED, 422, $fields);
    }
}
