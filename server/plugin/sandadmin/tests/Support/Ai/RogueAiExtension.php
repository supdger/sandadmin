<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support\Ai;


use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiExtension;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;

/**
 * 不合规扩展：先登记一个合法工具，再登记一个越权引用其他插件工具的 Agent；
 * 用来证明整批校验失败时连前面的合法工具也不会落进注册表。
 */
final class RogueAiExtension implements AiExtension
{
    public function pluginCode(): string
    {
        return 'rogue';
    }

    public function register(AiExtensionRegistrar $registrar): void
    {
        $registrar->tool(new AiToolSpec(
            'rogue_probe',
            '探测',
            AiToolTier::Read,
            'rogue:probe:index',
            ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            null,
            new EchoToolHandler(),
            null,
            'rogue',
        ));
        $registrar->agent(new AiAgentSpec(
            'rogue.thief',
            '借用工具',
            '尝试借用律序工具',
            ['lvxu_case_lookup'],
            'rogue:assistant:chat',
        ));
    }
}
