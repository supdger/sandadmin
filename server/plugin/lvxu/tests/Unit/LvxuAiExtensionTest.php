<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\tests\Unit;

use PHPUnit\Framework\TestCase;
use plugin\lvxu\app\ai\LvxuAiExtension;
use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Contract\KernelApi\FragmentCheck;
use Sandadmin\Module\Ai\AiExtensionCatalog;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;

final class LvxuAiExtensionTest extends TestCase
{
    private const CASE_NO = '（2026）鲁0202民初1001号';

    public function testWebmanConfigRegistersCaseAssistantAndLookupTool(): void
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
        $tool = $tools->get('lvxu_case_lookup');
        self::assertInstanceOf(AiToolSpec::class, $tool);
        self::assertSame('lvxu', $tool->owner);
        self::assertSame('lvxu:case:index', $tool->permission);
        self::assertSame(AiToolTier::Read, $tool->tier);
        self::assertSame(['party_name'], $tool->redactFields);
        self::assertNotNull($tool->outputSchema);

        $agent = $agents->get('lvxu.case_assistant');
        self::assertNotNull($agent);
        self::assertSame('律序案件助手', $agent->title);
        self::assertSame(['lvxu_case_lookup', 'knowledge_search'], $agent->tools);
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
        self::assertContains('lvxu:case:index', $codes);
        self::assertContains('lvxu:assistant:chat', $codes);
    }

    public function testSandboxChecksPermissionSchemaAndRedactsPartyName(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        (new AiExtensionCatalog([new LvxuAiExtension()]))->apply($tools, $agents, $knowledge);
        $probe = new FakePermissionProbe();
        $probe->addMember(1, 7);
        $audit = new MemoryToolAudit();
        $sandbox = new AiToolSandbox($tools, $probe, new AiRedactor(), null, $audit);
        $context = new AiToolContext(1, 7, 'req-lvxu-tool');

        $denied = $sandbox->invoke($context, 'lvxu_case_lookup', ['case_no' => self::CASE_NO]);
        self::assertSame('AI_TOOL_FORBIDDEN', $denied->errorCode);

        $probe->grant(1, 7, 'lvxu:case:index');
        $invalid = $sandbox->invoke($context, 'lvxu_case_lookup', ['case_no' => self::CASE_NO, 'unexpected' => true]);
        self::assertSame('AI_TOOL_SCHEMA', $invalid->errorCode);

        $allowed = $sandbox->invoke($context, 'lvxu_case_lookup', ['case_no' => self::CASE_NO]);
        self::assertTrue($allowed->succeeded());
        self::assertTrue($allowed->output['found'] ?? false);
        self::assertSame('[已脱敏]', $allowed->output['party_name'] ?? null);
        self::assertStringNotContainsString('张三', json_encode($allowed->output, JSON_UNESCAPED_UNICODE) ?: '');
        self::assertCount(3, $audit->events());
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
