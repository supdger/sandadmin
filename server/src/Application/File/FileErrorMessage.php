<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Application\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\File\FileException;

final class FileErrorMessage
{
    /** 文件领域拒绝统一回退到契约中文文案，避免错误码工厂的空内部消息透出到接口。 */
    public static function resolve(FileException $error): string
    {
        if ($error->errorCode === ErrorCodeRegistry::INTERNAL_ERROR || trim($error->getMessage()) === '') {
            return ErrorText::forCode($error->errorCode);
        }

        return $error->getMessage();
    }
}
