<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** AI 工具白名单注册表；未显式登记的名字永远不可执行。 */
final class AiToolRegistry
{
    /** @var array<string, AiToolSpec> */
    private array $tools = [];

    public function register(AiToolSpec $spec): void
    {
        if (isset($this->tools[$spec->name])) {
            throw new \InvalidArgumentException('AI 工具重复登记：' . $spec->name);
        }
        $this->tools[$spec->name] = $spec;
    }

    public function get(string $name): ?AiToolSpec
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * 按给定顺序取已登记工具；未登记名字直接略过，调用方据此做白名单交集。
     *
     * @param list<string> $names
     *
     * @return list<AiToolSpec>
     */
    public function specs(array $names): array
    {
        $specs = [];
        foreach (array_values(array_unique($names)) as $name) {
            if (isset($this->tools[$name])) {
                $specs[] = $this->tools[$name];
            }
        }

        return $specs;
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_keys($this->tools);
        sort($names);

        return $names;
    }
}
