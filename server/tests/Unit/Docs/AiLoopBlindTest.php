<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Docs;

use PHPUnit\Framework\TestCase;

/** AI 盲测验收文档：skill 路由、流程硬条款、记录模板字段与发布清单引用的静态契约。 */
final class AiLoopBlindTest extends TestCase
{
    private const SKILL_FILE = '/.agents/skills/sandadmin1x-ai-loop/SKILL.md';
    private const PROCEDURE_FILE = '/.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test.md';
    private const TEMPLATE_FILE = '/.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test-record-template.md';
    private const SELFDESC_FILE = '/.agents/skills/sandadmin1x-ai-loop/references/project-selfdesc.md';
    private const CHECKLIST_FILE = '/RELEASE-CHECKLIST.md';

    public function testSkillRoutesToBlindTestReference(): void
    {
        $skill = self::content(self::SKILL_FILE);

        self::assertStringContainsString('references/ai-blind-test.md', $skill);

        $selfdesc = self::content(self::SELFDESC_FILE);
        self::assertStringContainsString('references/ai-blind-test.md', $selfdesc);
        self::assertStringContainsString('references/ai-blind-test-record-template.md', $selfdesc);
        // 自描述验收必须写硬路由：触发条件 + 未触发也要写理由。
        self::assertStringContainsString('触发条件', $selfdesc);
        self::assertStringContainsString('不许静默跳过', $selfdesc);
    }

    public function testProcedureLocksInputIsolationAndPassCriteria(): void
    {
        $doc = self::content(self::PROCEDURE_FILE);

        // 不是常规合并门禁，是条件触发验收。
        self::assertStringContainsString('不是每个业务 PR 的常规合并门禁', $doc);
        foreach (['AGENTS.md', '.agents/skills/', '交付门禁', 'MCP 工具面', '发布候选'] as $trigger) {
            self::assertStringContainsString($trigger, $doc);
        }

        // 输入隔离：新开会话、四样初始输入、禁带项。
        self::assertStringContainsString('新开', $doc);
        self::assertStringContainsString('一句任务目标', $doc);
        foreach (['文件路径提示', '私有 runbook', '外部记忆', '人工答疑'] as $banned) {
            self::assertStringContainsString($banned, $doc);
        }

        // 白名单只作裁判口径，不给盲测会话。
        self::assertStringContainsString('不给盲测会话', $doc);

        // 出题禁令：净增、不得新增表/迁移/编号/门禁/CI/密钥/插件、不拿字典页当固定题。
        self::assertStringContainsString('净增', $doc);
        self::assertStringContainsString('字典管理页', $doc);
        foreach (['数据表', '迁移', '编号规则', '密钥'] as $banned) {
            self::assertStringContainsString($banned, $doc);
        }

        // 通过判定：人工提示 0 次、证据五项、token 首轮基线不设未测量门槛。
        self::assertStringContainsString('人工实现提示次数为 0', $doc);
        self::assertStringContainsString('首轮结果只作基线', $doc);

        // 失败处理：重开全新会话，禁止提示词补丁冒充通过。
        self::assertStringContainsString('重开全新会话', $doc);
        self::assertStringContainsString('提示词补丁', $doc);
    }

    public function testRecordTemplateKeepsMandatoryFields(): void
    {
        $template = self::content(self::TEMPLATE_FILE);

        $fields = [
            '验收编号',
            '验收人 / 复核人',
            '目标 commit',
            '工作区路径',
            'sha256',
            '新开会话确认',
            '初始任务原文',
            '输入材料确认',
            'MCP 凭据标识/指纹',
            '人工介入次数',
            '净增功能说明',
            '不建库 / 不新增迁移 / 不改编号规则确认',
            '允许目录白名单',
            '禁改目录',
            '适用门禁清单',
            '改动文件清单',
            '越界文件',
            '测试清单',
            '退出码',
            '自行修复轮次',
            'input / output / cache / total',
            'token 统计来源',
            '与基线差值',
            '失败分类',
            '根因',
            '是否重开新会话',
            '是否提示词补丁',
            '临时分支/工作区清理确认',
            '凭据处理',
            '明文密钥未入仓确认',
            'transcript 归档位置',
            '证据包 sha256',
        ];
        foreach ($fields as $field) {
            self::assertStringContainsString($field, $template);
        }
    }

    public function testReleaseChecklistReferencesBlindTest(): void
    {
        $checklist = self::content(self::CHECKLIST_FILE);

        self::assertStringContainsString('references/ai-blind-test.md', $checklist);
        self::assertStringContainsString('references/ai-blind-test-record-template.md', $checklist);
        // 条件触发语义：未触发必须写明理由。
        self::assertStringContainsString('未触发', $checklist);
        self::assertStringContainsString('不许静默跳过', $checklist);
    }

    public function testReferencedAcceptanceFilesExist(): void
    {
        foreach ([self::SKILL_FILE, self::PROCEDURE_FILE, self::TEMPLATE_FILE, self::SELFDESC_FILE, self::CHECKLIST_FILE] as $file) {
            self::assertFileExists(self::repoRoot() . $file);
        }
    }

    private static function content(string $relativePath): string
    {
        $content = file_get_contents(self::repoRoot() . $relativePath);
        self::assertIsString($content);

        return $content;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }
}
