<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 领域 Agent 注册表。登记时就核对工具白名单：引用的工具必须已登记，且只能是宿主
 * 内置工具或同一登记方的工具，杜绝插件 Agent 借用其他插件的写工具。
 */
final class AiAgentRegistry
{
    /** @var array<string, AiAgentSpec> */
    private array $agents = [];

    public function __construct(private readonly AiToolRegistry $tools)
    {
    }

    public function register(AiAgentSpec $agent): void
    {
        if (isset($this->agents[$agent->key])) {
            throw new \InvalidArgumentException('AI Agent 重复登记：' . $agent->key);
        }
        foreach ($agent->tools as $name) {
            $tool = $this->tools->get($name);
            if (!$tool instanceof AiToolSpec) {
                throw new \InvalidArgumentException('AI Agent 引用了未登记工具：' . $name);
            }
            if ($tool->owner !== AiToolSpec::HOST_OWNER && $tool->owner !== $agent->owner) {
                throw new \InvalidArgumentException('AI Agent 不能引用其他插件的工具：' . $name);
            }
            if (!$agent->maxTier->allows($tool->tier)) {
                throw new \InvalidArgumentException('AI Agent 工具分级超过 Agent 上限：' . $name);
            }
        }
        $this->agents[$agent->key] = $agent;
    }

    public function get(string $key): ?AiAgentSpec
    {
        return $this->agents[$key] ?? null;
    }

    /** @return list<AiAgentSpec> */
    public function all(): array
    {
        $agents = $this->agents;
        ksort($agents);

        return array_values($agents);
    }
}
