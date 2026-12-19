<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 已装配供应商的显式登记表；启动期登记完成后只读使用。 */
final class AiProviderRegistry
{
    /** @var array<string, AiProviderInterface> */
    private array $providers = [];

    public function register(AiProviderInterface $provider): void
    {
        $name = $provider->profile()->name;
        if (isset($this->providers[$name])) {
            throw new \InvalidArgumentException('AI 供应商重复登记：' . $name);
        }
        $this->providers[$name] = $provider;
    }

    public function get(string $name): AiProviderInterface
    {
        $provider = $this->providers[$name] ?? null;
        if (!$provider instanceof AiProviderInterface) {
            throw new AiException('AI 供应商未登记', 'AI_PROVIDER_UNKNOWN');
        }

        return $provider;
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_keys($this->providers);
        sort($names);

        return $names;
    }
}
