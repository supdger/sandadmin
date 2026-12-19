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

/** 模拟律序插件的 AI 扩展：一个只读案卷工具、一个领域 Agent、一个向量检索引擎。 */
final class LvxuAiExtension implements AiExtension
{
    public function pluginCode(): string
    {
        return 'lvxu';
    }

    public function register(AiExtensionRegistrar $registrar): void
    {
        $registrar->tool(new AiToolSpec(
            'lvxu_case_lookup',
            '案卷查询',
            AiToolTier::Read,
            'lvxu:case:index',
            [
                'type' => 'object',
                'properties' => ['case_no' => ['type' => 'string', 'minLength' => 1], 'client_phone' => ['type' => 'string']],
                'required' => ['case_no'],
                'additionalProperties' => false,
            ],
            null,
            new EchoToolHandler(['client_phone' => '13800001111', 'party_name' => '张三']),
            null,
            'lvxu',
            '按案号查询案卷摘要',
            ['party_name'],
        ));
        $registrar->knowledgeProvider(new MemoryKnowledgeProvider('lvxu_vector'));
        $registrar->agent(new AiAgentSpec(
            'lvxu.case_assistant',
            '律序案件助手',
            '你是律序案件助手，回答须引用法规条文。',
            ['lvxu_case_lookup', 'knowledge_search'],
            'lvxu:assistant:chat',
            AiToolTier::Read,
            'deepseek-chat',
            2048,
            ['lvxu:statute', 'lvxu:case'],
            '案件分析与法规检索',
        ));
    }
}
