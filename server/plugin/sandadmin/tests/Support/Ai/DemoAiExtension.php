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

/** 示例插件的 AI 扩展：一个只读记录工具、一个领域 Agent、一个向量检索引擎。 */
final class DemoAiExtension implements AiExtension
{
    public function pluginCode(): string
    {
        return 'sand-demo';
    }

    public function register(AiExtensionRegistrar $registrar): void
    {
        $registrar->tool(new AiToolSpec(
            'sand_demo_record_lookup',
            '示例记录查询',
            AiToolTier::Read,
            'sand_demo:record:index',
            [
                'type' => 'object',
                'properties' => ['record_no' => ['type' => 'string', 'minLength' => 1], 'client_phone' => ['type' => 'string']],
                'required' => ['record_no'],
                'additionalProperties' => false,
            ],
            null,
            new EchoToolHandler(['client_phone' => '13800001111', 'party_name' => '张三']),
            null,
            'sand_demo',
            '按编号查询示例记录摘要',
            ['party_name'],
        ));
        $registrar->knowledgeProvider(new MemoryKnowledgeProvider('sand_demo_vector'));
        $registrar->agent(new AiAgentSpec(
            'sand_demo.assistant',
            '示例助手',
            '你是示例助手，回答须引用来源。',
            ['sand_demo_record_lookup', 'knowledge_search'],
            'sand_demo:assistant:chat',
            AiToolTier::Read,
            'deepseek-chat',
            2048,
            ['sand_demo:statute', 'sand_demo:record'],
            '示例记录分析与检索',
        ));
    }
}
