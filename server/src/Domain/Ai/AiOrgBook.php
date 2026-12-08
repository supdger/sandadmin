<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 启动期注入的不可变组织配置表；适合配置装配与测试，不是请求态缓存。 */
final readonly class AiOrgBook implements AiOrgStore
{
    /** @var array<int, AiOrgConfig> */
    private array $configs;

    /** @param array<array-key, mixed> $configs */
    public function __construct(array $configs)
    {
        $clean = [];
        foreach ($configs as $config) {
            if (!$config instanceof AiOrgConfig) {
                throw new \InvalidArgumentException('组织配置类型非法');
            }
            if (isset($clean[$config->orgId])) {
                throw new \InvalidArgumentException('组织 AI 配置重复登记');
            }
            $clean[$config->orgId] = $config;
        }
        $this->configs = $clean;
    }

    public function get(int $orgId): ?AiOrgConfig
    {
        return $this->configs[$orgId] ?? null;
    }
}
