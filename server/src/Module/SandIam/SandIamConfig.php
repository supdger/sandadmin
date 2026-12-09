<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\SandIam;

/**
 * SandIAM 独立协议配置。issuer/audience 与平台后台会话、机器令牌完全分开；
 * 缺省 audience 固定为 sandiam，部署只允许改域名与受众名，不允许复用后台值。
 */
final readonly class SandIamConfig
{
    public function __construct(
        public string $issuer,
        public string $audience,
        public int $codeTtlSeconds = 600,
    ) {
        if ($this->issuer === '' || $this->audience === '') {
            throw new \InvalidArgumentException('SandIAM issuer and audience must not be empty');
        }
    }

    public static function fromEnv(): self
    {
        $issuer = function_exists('env') ? env('SAND_IAM_ISSUER') : getenv('SAND_IAM_ISSUER');
        $audience = function_exists('env') ? env('SAND_IAM_AUDIENCE') : getenv('SAND_IAM_AUDIENCE');

        return new self(
            is_string($issuer) && trim($issuer) !== '' ? rtrim(trim($issuer), '/') : 'http://localhost:8787',
            is_string($audience) && trim($audience) !== '' ? trim($audience) : 'sandiam',
        );
    }
}
