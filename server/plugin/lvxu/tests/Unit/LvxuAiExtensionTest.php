<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Unit;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\ai\LvxuAiExtension;
use plugin\lvxu\app\service\CaseBookService;
use plugin\lvxu\app\service\CaseStore;
use plugin\lvxu\tests\LvxuTestKit;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Contract\KernelApi\FragmentCheck;
use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\AiExtensionCatalog;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;
use Sandadmin\Tests\Support\Ai\SequenceIdSource;
use Sandadmin\Tests\Support\FixedClock;

final class LvxuAiExtensionTest extends TestCase
{
    private const CASE_NO = '（2026）鲁0202民初1001号';

    public function testWebmanConfigRegistersCaseAssistantAndTools(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/ai.php';
        self::assertIsArray($config);
        $declared = $config['extensions'] ?? null;
        self::assertIsArray($declared);
        self::assertCount(1, $declared);
        $factory = $declared[0];
        self::assertInstanceOf(\Closure::class, $factory);
        $extension = $factory();
        self::assertInstanceOf(LvxuAiExtension::class, $extension);

        [$tools, $agents, $knowledge] = $this->registries();
        $applied = (new AiExtensionCatalog([$extension]))->apply($tools, $agents, $knowledge);

        self::assertSame(['lvxu'], $applied);
        foreach (['lvxu_case_lookup', 'lvxu_deadline_check', 'lvxu_document_draft'] as $name) {
            $tool = $tools->get($name);
            self::assertInstanceOf(AiToolSpec::class, $tool);
            self::assertSame('lvxu', $tool->owner);
            self::assertSame('lvxu:case:index', $tool->permission);
            self::assertSame(AiToolTier::Read, $tool->tier);
            self::assertSame(['party_name'], $tool->redactFields);
            self::assertNotNull($tool->outputSchema);
        }

        $agent = $agents->get('lvxu.case_assistant');
        self::assertNotNull($agent);
        self::assertSame('律序案件助手', $agent->title);
        self::assertSame(['lvxu_case_lookup', 'lvxu_deadline_check', 'lvxu_document_draft', 'knowledge_search'], $agent->tools);
        self::assertSame(['lvxu:statute', 'lvxu:case'], $agent->knowledgeScopes);
        self::assertSame('lvxu:assistant:chat', $agent->permission);
        self::assertSame(AiToolTier::Read, $agent->maxTier);
    }

    public function testContractFragmentAlignsAndExposesRolePermissions(): void
    {
        $pluginDir = dirname(__DIR__, 2);
        $problems = FragmentCheck::check($pluginDir, dirname($pluginDir, 3) . '/contract/openapi.yaml');
        self::assertSame([], $problems, implode("\n", $problems));

        $codes = [];
        foreach (PermissionRegistry::TREE as $node) {
            foreach ($node['actions'] as $action) {
                $codes[] = $node['menu_key'] . ':' . $action['action'];
            }
        }
        foreach (['lvxu:case:index', 'lvxu:case:create', 'lvxu:case:update', 'lvxu:case:delete', 'lvxu:knowledge:create', 'lvxu:knowledge:search', 'lvxu:assistant:chat'] as $code) {
            self::assertContains($code, $codes);
        }
    }

    public function testSandboxChecksPermissionSchemaRedactionAndRunsNewTools(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        try {
            LvxuTestKit::createCaseSchema($connection);
            $store = new CaseStore($connection, new SequenceIdSource(24), new FixedClock('2026-12-19 08:00:00'));
            $store->create(1, 7, [
                'docket_no' => self::CASE_NO,
                'title' => '张三民间借贷纠纷',
                'party_name' => '张三',
                'cause' => '民间借贷纠纷',
                'stage' => 'evidence',
                'evidence_due_date' => '2026-12-25',
                'owner_name' => '李律师',
                'note' => '张三主张偿还借款本金及利息。',
            ]);
            [$tools, $agents, $knowledge] = $this->registries();
            (new AiExtensionCatalog([new LvxuAiExtension(new CaseBookService($store))]))->apply($tools, $agents, $knowledge);
            $probe = new FakePermissionProbe();
            $probe->addMember(1, 7);
            $audit = new MemoryToolAudit();
            $sandbox = new AiToolSandbox($tools, $probe, new AiRedactor(), null, $audit);
            $context = new AiToolContext(1, 7, 'req-lvxu-tool');

            $denied = $sandbox->invoke($context, 'lvxu_case_lookup', ['docket_no' => self::CASE_NO]);
            self::assertSame('AI_TOOL_FORBIDDEN', $denied->errorCode);

            $probe->grant(1, 7, 'lvxu:case:index');
            $invalid = $sandbox->invoke($context, 'lvxu_case_lookup', ['docket_no' => self::CASE_NO, 'unexpected' => true]);
            self::assertSame('AI_TOOL_SCHEMA', $invalid->errorCode);

            $allowed = $sandbox->invoke($context, 'lvxu_case_lookup', ['docket_no' => self::CASE_NO]);
            self::assertTrue($allowed->succeeded());
            self::assertTrue($allowed->output['found'] ?? false);
            self::assertSame('[已脱敏]', $allowed->output['party_name'] ?? null);
            self::assertStringNotContainsString('张三', json_encode($allowed->output, JSON_UNESCAPED_UNICODE) ?: '');

            $deadline = $sandbox->invoke($context, 'lvxu_deadline_check', ['days' => 30, 'docket_no' => self::CASE_NO]);
            self::assertTrue($deadline->succeeded());
            $deadlineItems = LvxuTestKit::arrayListValue($deadline->output, 'items');
            self::assertSame('evidence', LvxuTestKit::stringValue($deadlineItems[0], 'deadline_type'));
            self::assertSame('[已脱敏]', LvxuTestKit::stringValue($deadlineItems[0], 'party_name'));
            self::assertStringNotContainsString('张三', json_encode($deadline->output, JSON_UNESCAPED_UNICODE) ?: '');

            $draft = $sandbox->invoke($context, 'lvxu_document_draft', [
                'docket_no' => self::CASE_NO,
                'document_type' => 'complaint',
                'authorities' => ['《中华人民共和国民法典》第六百七十五条'],
            ]);
            self::assertTrue($draft->succeeded());
            self::assertSame('complaint', $draft->output['document_type'] ?? null);
            $outline = LvxuTestKit::arrayListValue($draft->output, 'outline');
            self::assertNotEmpty($outline);
            self::assertSame('caption', LvxuTestKit::stringValue($outline[0], 'section'));
            self::assertSame('[已脱敏]', $draft->output['party_name'] ?? null);
            self::assertStringNotContainsString('张三', json_encode($draft->output, JSON_UNESCAPED_UNICODE) ?: '');
            self::assertCount(5, $audit->events());
        } finally {
            $connection->close();
        }
    }

    /** @return array{AiToolRegistry, AiAgentRegistry, AiKnowledgeRegistry} */
    private function registries(): array
    {
        $tools = new AiToolRegistry();
        $tools->register(new AiToolSpec(
            'knowledge_search',
            '知识库检索',
            AiToolTier::Read,
            'ai:knowledge:search',
            ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            null,
            new EchoToolHandler(),
        ));

        return [$tools, new AiAgentRegistry($tools), new AiKnowledgeRegistry()];
    }
}
