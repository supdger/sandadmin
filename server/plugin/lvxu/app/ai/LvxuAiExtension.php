<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\ai;

use plugin\lvxu\app\Permission;
use plugin\lvxu\app\service\CaseBookService;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiExtension;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;

/** 律序接入 SandAI 的声明式入口；只做登记，不做 I/O。 */
final class LvxuAiExtension implements AiExtension
{
    public function __construct(private readonly ?CaseBookService $cases = null)
    {
    }

    public function pluginCode(): string
    {
        return 'lvxu';
    }

    #[Permission('案件助手对话', 'lvxu:assistant:chat')]
    public function register(AiExtensionRegistrar $registrar): void
    {
        $cases = $this->cases ?? new CaseBookService();
        $registrar->tool(new AiToolSpec(
            'lvxu_case_lookup',
            '案卷查询',
            AiToolTier::Read,
            'lvxu:case:index',
            CaseLookupTool::inputSchema(),
            CaseLookupTool::outputSchema(),
            new CaseLookupTool($cases),
            null,
            'lvxu',
            '按案号查询案卷摘要',
            ['party_name'],
        ));
        $registrar->tool(new AiToolSpec(
            'lvxu_deadline_check',
            '期限检查',
            AiToolTier::Read,
            'lvxu:case:index',
            DeadlineCheckTool::inputSchema(),
            DeadlineCheckTool::outputSchema(),
            new DeadlineCheckTool($cases),
            null,
            'lvxu',
            '按案件或天数查询近期举证、开庭、上诉期限',
            ['party_name'],
        ));
        $registrar->tool(new AiToolSpec(
            'lvxu_document_draft',
            '文书大纲',
            AiToolTier::Read,
            'lvxu:case:index',
            DocumentDraftTool::inputSchema(),
            DocumentDraftTool::outputSchema(),
            new DocumentDraftTool($cases),
            null,
            'lvxu',
            '基于案件要素与已检索法规生成诉讼文书草稿大纲',
            ['party_name'],
        ));
        $registrar->agent(new AiAgentSpec(
            'lvxu.case_assistant',
            '律序案件助手',
            '你是律序案件助手。回答法律问题时应先使用知识库检索核对法规依据，需要案卷信息时使用案卷查询工具；涉及期限时使用期限检查工具；需要起草诉讼文书时使用文书大纲工具生成结构化草稿。引用知识库内容必须用 [序号] 标注来源，不确定时明确说明；草稿不是正式法律意见，必须提示承办律师核对。',
            ['lvxu_case_lookup', 'lvxu_deadline_check', 'lvxu_document_draft', 'knowledge_search'],
            'lvxu:assistant:chat',
            AiToolTier::Read,
            null,
            2048,
            ['lvxu:statute', 'lvxu:case'],
            '案件分析、期限提醒、文书大纲与法规检索',
        ));
    }
}
