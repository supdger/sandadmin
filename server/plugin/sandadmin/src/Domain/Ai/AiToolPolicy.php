<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 单次调用通道对工具闸门的额外收窄：Agent 绑定的工具白名单与读写分级上限。
 * 只能收窄、不能放宽——注册表、组织、权限、Schema、高危确认照常逐项检查。
 */
final readonly class AiToolPolicy
{
    /** @var list<string>|null */
    public ?array $allowedTools;

    /** @param list<string>|null $allowedTools null 表示不额外限制工具名 */
    public function __construct(?array $allowedTools, public AiToolTier $maxTier)
    {
        $this->allowedTools = $allowedTools === null ? null : array_values(array_unique($allowedTools));
    }

    public static function forAgent(AiAgentSpec $agent): self
    {
        return new self($agent->tools, $agent->maxTier);
    }

    public function allowsTool(string $tool): bool
    {
        return $this->allowedTools === null || in_array($tool, $this->allowedTools, true);
    }
}
