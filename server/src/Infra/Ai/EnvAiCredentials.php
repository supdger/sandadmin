<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Ai;

use Sandadmin\Domain\Ai\AiCredentials;
use Sandadmin\Domain\Ai\AiException;

/** 环境变量密钥读取器；密钥引用映射为大写环境变量名，明文不落库、不进日志。 */
final readonly class EnvAiCredentials implements AiCredentials
{
    public function secret(string $reference): string
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,127}$/', $reference) !== 1) {
            throw new AiException('AI 密钥引用格式非法', 'AI_CREDENTIAL_REFERENCE');
        }
        $name = strtoupper(str_replace(['.', '-'], '_', $reference));
        $value = function_exists('env') ? env($name, '') : getenv($name);
        if (!is_string($value) || trim($value) === '') {
            throw new AiException('AI 供应商密钥未配置', 'AI_CREDENTIAL_MISSING');
        }

        return trim($value);
    }
}
