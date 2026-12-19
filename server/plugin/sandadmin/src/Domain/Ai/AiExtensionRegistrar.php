<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

use Sandadmin\Domain\Plugin\ExtensionRules;

/**
 * 单个插件的登记口：先暂存，commit() 时整批校验后一次性写入注册表，任何一项不合规
 * 整个插件都不生效，避免半登记。命名约束保证插件之间、插件与宿主之间不能互相顶替：
 * 工具名以「插件标识_」开头、工具与 Agent 权限码域等于契约插件权限域、Agent 标识以「插件标识.」开头。
 */
final class AiExtensionRegistrar
{
    /** @var list<AiToolSpec> */
    private array $tools = [];

    /** @var list<AiAgentSpec> */
    private array $agents = [];

    /** @var list<AiKnowledgeProvider> */
    private array $providers = [];

    public readonly string $pluginCode;

    private readonly string $permissionDomain;

    public function __construct(string $pluginCode)
    {
        $normalized = ExtensionRules::normalizedPluginCode($pluginCode);
        if ($normalized === AiToolSpec::HOST_OWNER) {
            throw new \InvalidArgumentException('AI 扩展插件标识非法或与宿主保留标识冲突');
        }
        $canonical = ExtensionRules::canonicalPluginCode($normalized);
        if (preg_match('/^[a-z]/', $normalized) !== 1
            || $canonical === 'sand_'
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $canonical) !== 1) {
            throw new \InvalidArgumentException('AI 扩展插件标识非法或与宿主保留标识冲突');
        }
        $this->pluginCode = $canonical;
        $this->permissionDomain = ExtensionRules::pluginPermissionDomain($canonical);
    }

    public function tool(AiToolSpec $spec): void
    {
        if ($spec->owner !== $this->pluginCode) {
            throw new \InvalidArgumentException('AI 工具登记方必须等于插件标识：' . $spec->name);
        }
        if (!str_starts_with($spec->name, $this->pluginCode . '_')) {
            throw new \InvalidArgumentException('插件 AI 工具名必须以插件标识加下划线开头：' . $spec->name);
        }
        if (!str_starts_with($spec->permission, $this->permissionDomain . ':')) {
            throw new \InvalidArgumentException('插件 AI 工具权限码域必须等于插件权限域：' . $spec->name);
        }
        $this->tools[] = $spec;
    }

    public function agent(AiAgentSpec $agent): void
    {
        if ($agent->owner !== $this->pluginCode) {
            throw new \InvalidArgumentException('Agent 标识前缀必须等于插件标识：' . $agent->key);
        }
        if (!str_starts_with($agent->permission, $this->permissionDomain . ':')) {
            throw new \InvalidArgumentException('插件 Agent 权限码域必须等于插件权限域：' . $agent->key);
        }
        $this->agents[] = $agent;
    }

    public function knowledgeProvider(AiKnowledgeProvider $provider): void
    {
        $this->providers[] = $provider;
    }

    /**
     * 整批校验后写入；校验阶段不改任何注册表。
     *
     * @throws \InvalidArgumentException 任一项冲突或引用非法
     */
    public function commit(AiToolRegistry $tools, AiAgentRegistry $agents, AiKnowledgeRegistry $knowledge): void
    {
        $staged = [];
        foreach ($this->tools as $spec) {
            if ($tools->get($spec->name) !== null || isset($staged[$spec->name])) {
                throw new \InvalidArgumentException('AI 工具重复登记：' . $spec->name);
            }
            $staged[$spec->name] = $spec;
        }
        $engines = [];
        foreach ($this->providers as $provider) {
            $engine = $provider->engine();
            if ($knowledge->has($engine) || isset($engines[$engine])) {
                throw new \InvalidArgumentException('知识库检索引擎重复登记：' . $engine);
            }
            $engines[$engine] = true;
        }
        $keys = [];
        foreach ($this->agents as $agent) {
            if ($agents->get($agent->key) !== null || isset($keys[$agent->key])) {
                throw new \InvalidArgumentException('AI Agent 重复登记：' . $agent->key);
            }
            $keys[$agent->key] = true;
            foreach ($agent->tools as $name) {
                $tool = $staged[$name] ?? $tools->get($name);
                if (!$tool instanceof AiToolSpec) {
                    throw new \InvalidArgumentException('AI Agent 引用了未登记工具：' . $name);
                }
                if ($tool->owner !== AiToolSpec::HOST_OWNER && $tool->owner !== $this->pluginCode) {
                    throw new \InvalidArgumentException('AI Agent 不能引用其他插件的工具：' . $name);
                }
                if (!$agent->maxTier->allows($tool->tier)) {
                    throw new \InvalidArgumentException('AI Agent 工具分级超过 Agent 上限：' . $name);
                }
            }
        }
        foreach ($staged as $spec) {
            $tools->register($spec);
        }
        foreach ($this->providers as $provider) {
            $knowledge->register($provider);
        }
        foreach ($this->agents as $agent) {
            $agents->register($agent);
        }
    }
}
