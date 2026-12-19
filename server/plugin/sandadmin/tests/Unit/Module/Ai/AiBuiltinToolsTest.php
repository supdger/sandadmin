<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\A2UiCardFactory;
use Sandadmin\Module\Ai\A2UiValidator;
use Sandadmin\Module\Ai\AiBuiltinTools;
use Sandadmin\Module\Ai\AiChatPlan;
use Sandadmin\Module\Ai\AiProviderConfig;
use Sandadmin\Module\Ai\AiProviderWire;
use Sandadmin\Module\Ai\Tool\KnowledgeSearchTool;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;

final class AiBuiltinToolsTest extends TestCase
{
    public function testEmptyToolInputEncodesPropertiesAsObject(): void
    {
        $wire = AiProviderWire::request($this->provider('openai'), 'sk-test', [], '你好', $this->plan(AiBuiltinTools::defaultAgent(), [$this->emptyTool()]));

        self::assertStringContainsString('"properties":{}', $wire['body']);
        self::assertStringNotContainsString('"properties":[]', $wire['body']);
    }

    public function testDefaultAgentBindsOnlyReadOnlyDiagnostics(): void
    {
        $agent = AiBuiltinTools::defaultAgent();

        self::assertSame(AiAgentSpec::DEFAULT_KEY, $agent->key);
        self::assertSame(AiToolTier::Read, $agent->maxTier);
        self::assertSame(['system_health', 'audit_log_summary', 'task_queue_status', 'org_role_stats'], $agent->tools);
        self::assertSame([], $agent->knowledgeScopes);
    }

    public function testAgentPlanDrivesPromptToolsModelAndTokenLimit(): void
    {
        $agent = new AiAgentSpec('lvxu.case_assistant', '律序案件助手', '你是律序案件助手。', ['knowledge_search'], 'lvxu:assistant:chat', AiToolTier::Read, 'deepseek-reasoner', 2048, ['lvxu:statute']);
        $knowledge = new AiToolSpec(KnowledgeSearchTool::NAME, '知识库检索', AiToolTier::Read, 'ai:knowledge:search', KnowledgeSearchTool::inputSchema(), null, new EchoToolHandler(), null, AiToolSpec::HOST_OWNER, '检索授权知识库');
        $plan = $this->plan($agent, [$knowledge], 'deepseek-reasoner');

        foreach (['openai', 'anthropic'] as $driver) {
            $body = json_decode(AiProviderWire::request($this->provider($driver), 'sk-test', [], '民法典第 188 条', $plan)['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            self::assertSame('deepseek-reasoner', $body['model'], 'Agent 默认模型覆盖供应商登记模型');
            self::assertSame(2048, $body['max_tokens']);
            $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            self::assertStringContainsString('你是律序案件助手。', $encoded);
            self::assertStringContainsString('knowledge_search', $encoded);
            self::assertStringContainsString('[序号]', $encoded, '绑定知识库的 Agent 要求模型标注引用序号');
            self::assertStringNotContainsString('system_health', $encoded, '模型只看得到 Agent 白名单内的工具');
        }
    }

    public function testToolRoundIsReturnedToOpenAiAsToolMessages(): void
    {
        $body = json_decode(
            AiProviderWire::request($this->provider('openai'), 'sk-test', [], '请查询系统健康', $this->plan(AiBuiltinTools::defaultAgent(), []), [$this->toolRound()])['body'],
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($body);
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"role":"assistant"', $encoded);
        self::assertStringContainsString('"content":"我先查询。"', $encoded);
        self::assertStringContainsString('"id":"call_1"', $encoded);
        self::assertStringContainsString('"arguments":"{}"', $encoded);
        self::assertStringContainsString('"role":"tool"', $encoded);
        self::assertStringContainsString('"tool_call_id":"call_1"', $encoded);
        self::assertStringContainsString('succeeded', $encoded);
        self::assertStringContainsString('database_ok', $encoded);
    }

    public function testToolRoundIsReturnedToAnthropicAsToolResultBlocks(): void
    {
        $body = json_decode(
            AiProviderWire::request($this->provider('anthropic'), 'sk-test', [], '请查询系统健康', $this->plan(AiBuiltinTools::defaultAgent(), []), [$this->toolRound()])['body'],
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($body);
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"type":"text"', $encoded);
        self::assertStringContainsString('"type":"tool_use"', $encoded);
        self::assertStringContainsString('"id":"call_1"', $encoded);
        self::assertStringContainsString('"type":"tool_result"', $encoded);
        self::assertStringContainsString('"tool_use_id":"call_1"', $encoded);
        self::assertStringContainsString('"is_error":false', $encoded);
        self::assertStringContainsString('database_ok', $encoded);
    }

    /** @return array{text:string,calls:list<array{id:string,name:string,arguments:array<string,mixed>,state:string,error_code:?string,output:array<string,mixed>}>} */
    private function toolRound(): array
    {
        return [
            'text' => '我先查询。',
            'calls' => [
                [
                    'id' => 'call_1',
                    'name' => 'system_health',
                    'arguments' => [],
                    'state' => 'succeeded',
                    'error_code' => null,
                    'output' => ['database_ok' => true],
                ],
            ],
        ];
    }

    public function testPlanWithoutToolsOmitsToolFields(): void
    {
        $agent = new AiAgentSpec('lvxu.chat', '闲聊', '只聊天', [], 'lvxu:assistant:chat');

        $body = json_decode(AiProviderWire::request($this->provider('openai'), 'sk-test', [], 'hi', $this->plan($agent, []))['body'], true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($body);
        self::assertArrayNotHasKey('tools', $body);
        self::assertArrayNotHasKey('tool_choice', $body);
    }

    public function testCitationCardPassesA2UiWhitelist(): void
    {
        $card = (new A2UiCardFactory(new A2UiValidator()))->citationCard([
            ['index' => 1, 'title' => '《民法典》第一百八十八条', 'snippet' => '向人民法院请求保护民事权利的诉讼时效期间为三年。'],
            ['index' => 2, 'title' => '<b>粗体</b>标题', 'snippet' => '摘要'],
        ]);

        $encoded = json_encode($card, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        self::assertStringContainsString('[1] 《民法典》第一百八十八条', $encoded);
        self::assertStringNotContainsString('<b>', $encoded, '标题中的标签被守门剥掉');
        self::assertStringContainsString('"component":"List"', $encoded);
    }

    /** @param list<AiToolSpec> $tools */
    private function plan(AiAgentSpec $agent, array $tools, string $model = 'gpt-4o-mini'): AiChatPlan
    {
        return new AiChatPlan($agent, $tools, $model);
    }

    private function emptyTool(): AiToolSpec
    {
        return new AiToolSpec('system_health', '系统健康', AiToolTier::Read, 'ai:health:index', ['type' => 'object', 'properties' => [], 'additionalProperties' => false], null, new EchoToolHandler());
    }

    private function provider(string $driver): AiProviderConfig
    {
        return new AiProviderConfig(1, 1, 'p', $driver, 'https://api.example.com', 'gpt-4o-mini', 'cipher', 'abcd', 1, 1);
    }
}
