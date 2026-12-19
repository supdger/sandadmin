<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\ai;

use plugin\lvxu\app\Permission;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiExtension;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;

/** 律序接入 SandAI 的声明式入口；只做登记，不做 I/O。 */
#[Permission('律序案件助手', 'lvxu:assistant:chat')]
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
            CaseLookupTool::inputSchema(),
            CaseLookupTool::outputSchema(),
            new CaseLookupTool(),
            null,
            'lvxu',
            '按案号查询案卷摘要',
            ['party_name'],
        ));
        $registrar->agent(new AiAgentSpec(
            'lvxu.case_assistant',
            '律序案件助手',
            '你是律序案件助手。回答法律问题时应先使用知识库检索核对法规依据，需要案卷信息时使用案卷查询工具；引用知识库内容必须用 [序号] 标注来源，不确定时明确说明。',
            ['lvxu_case_lookup', 'knowledge_search'],
            'lvxu:assistant:chat',
            AiToolTier::Read,
            null,
            2048,
            ['lvxu:statute', 'lvxu:case'],
            '案件分析、案卷摘要查询与法规检索',
        ));
    }
}
