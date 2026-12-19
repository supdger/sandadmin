<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;


/** 检索引擎注册表：engine 标识 => 实现；重复登记直接拒绝，未登记引擎的集合检索时被跳过。 */
final class AiKnowledgeRegistry
{
    /** @var array<string, AiKnowledgeProvider> */
    private array $providers = [];

    public function register(AiKnowledgeProvider $provider): void
    {
        $engine = $provider->engine();
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $engine) !== 1) {
            throw new \InvalidArgumentException('知识库检索引擎标识非法');
        }
        if (isset($this->providers[$engine])) {
            throw new \InvalidArgumentException('知识库检索引擎重复登记：' . $engine);
        }
        $this->providers[$engine] = $provider;
    }

    public function has(string $engine): bool
    {
        return isset($this->providers[$engine]);
    }

    public function get(string $engine): ?AiKnowledgeProvider
    {
        return $this->providers[$engine] ?? null;
    }

    /** @return list<string> */
    public function engines(): array
    {
        $engines = array_keys($this->providers);
        sort($engines);

        return $engines;
    }
}
