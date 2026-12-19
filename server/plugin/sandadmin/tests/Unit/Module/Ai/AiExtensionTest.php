<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiAgentRegistry;
use Sandadmin\Domain\Ai\AiAgentSpec;
use Sandadmin\Domain\Ai\AiExtensionRegistrar;
use Sandadmin\Domain\Ai\AiKnowledgeRegistry;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Module\Ai\AiExtensionCatalog;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\DemoAiExtension;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;
use Sandadmin\Tests\Support\Ai\RogueAiExtension;

final class AiExtensionTest extends TestCase
{
    public function testPluginRegistersToolsAgentAndKnowledgeEngine(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();

        $applied = (new AiExtensionCatalog([new DemoAiExtension()]))->apply($tools, $agents, $knowledge);

        self::assertSame(['sand_demo'], $applied);
        $tool = $tools->get('sand_demo_record_lookup');
        self::assertInstanceOf(AiToolSpec::class, $tool);
        self::assertSame('sand_demo', $tool->owner);
        self::assertSame(['party_name'], $tool->redactFields);
        $agent = $agents->get('sand_demo.assistant');
        self::assertInstanceOf(AiAgentSpec::class, $agent);
        self::assertSame('sand_demo', $agent->owner);
        self::assertSame(['sand_demo:statute', 'sand_demo:record'], $agent->knowledgeScopes);
        self::assertSame('deepseek-chat', $agent->model);
        self::assertTrue($knowledge->has('sand_demo_vector'));
    }

    public function testInvalidExtensionIsSkippedWithoutPartialRegistration(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();

        $applied = (new AiExtensionCatalog([new DemoAiExtension(), new RogueAiExtension()]))->apply($tools, $agents, $knowledge);

        self::assertSame(['sand_demo'], $applied, '越权插件被整体跳过，其他插件照常登记');
        self::assertNull($tools->get('sand_rogue_probe'), '整批校验失败时合法工具也不能半登记');
        self::assertNull($agents->get('sand_rogue.thief'));
    }

    public function testToolNameMustCarryPluginPrefix(): void
    {
        $registrar = new AiExtensionRegistrar('sand_demo');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('case_lookup', 'sand_demo:case:index', 'sand_demo'));
    }

    public function testToolPermissionDomainMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('sand_demo');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('sand_demo_users', 'system:user:index', 'sand_demo'));
    }

    public function testSamplePluginCodeFormsUseOneCanonicalPermissionDomain(): void
    {
        $registrar = new AiExtensionRegistrar('sand-demo');

        self::assertSame('sand_demo', $registrar->pluginCode);
        self::assertSame('sand_demo', (new AiExtensionRegistrar('demo'))->pluginCode);
        self::assertSame('sand_demo', (new AiExtensionRegistrar('sand_demo'))->pluginCode);
        $registrar->tool($this->tool('sand_demo_record_search', 'sand_demo:record:read', 'sand_demo'));
        $registrar->agent(new AiAgentSpec(
            'sand_demo.assistant',
            '示例助手',
            '示例提示词',
            ['sand_demo_record_search'],
            'sand_demo:assistant:chat',
        ));
    }

    public function testToolOwnerMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('sand_demo');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('sand_demo_case', 'sand_demo:case:index', AiToolSpec::HOST_OWNER));
    }

    public function testHostCodeIsReserved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiExtensionRegistrar('sandadmin');
    }

    public function testPluginCannotShadowHostTool(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $tools->register($this->tool('sand_demo_dup', 'sand_demo:case:index', 'sand_demo'));
        $registrar = new AiExtensionRegistrar('sand_demo');
        $registrar->tool($this->tool('sand_demo_dup', 'sand_demo:case:index', 'sand_demo'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testAgentCannotExceedItsTierCeiling(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('sand_demo');
        $registrar->tool($this->tool('sand_demo_case_close', 'sand_demo:case:update', 'sand_demo', AiToolTier::Write));
        $registrar->agent(new AiAgentSpec('sand_demo.closer', '结案助手', '结案', ['sand_demo_case_close'], 'sand_demo:assistant:chat'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testAgentMayOptIntoWriteTierButNeverHighRisk(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('sand_demo');
        $registrar->tool($this->tool('sand_demo_note_add', 'sand_demo:note:create', 'sand_demo', AiToolTier::Write));
        $registrar->agent(new AiAgentSpec('sand_demo.writer', '记录助手', '写备注', ['sand_demo_note_add'], 'sand_demo:assistant:chat', AiToolTier::Write));
        $registrar->commit($tools, $agents, $knowledge);
        self::assertNotNull($agents->get('sand_demo.writer'));

        $this->expectException(\InvalidArgumentException::class);
        new AiAgentSpec('sand_demo.danger', '高危', '高危', [], 'sand_demo:assistant:chat', AiToolTier::HighRisk);
    }

    public function testAgentKeyPrefixMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('sand_demo');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->agent(new AiAgentSpec('other.assistant', '助手', '提示词', [], 'sand_demo:assistant:chat'));
    }

    public function testDuplicateKnowledgeEngineIsRejected(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('sand_demo');
        $registrar->knowledgeProvider(new MemoryKnowledgeProvider('database'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testCatalogCollectsWebmanPluginConfigAndSkipsInvalidClasses(): void
    {
        $catalog = AiExtensionCatalog::fromPluginConfig([
            'sandadmin' => ['ai' => ['extensions' => []], 'app' => ['debug' => false]],
            'sand_demo' => ['ai' => ['extensions' => [
                static fn (): DemoAiExtension => new DemoAiExtension(),
                DemoAiExtension::class,
                static fn (): \stdClass => new \stdClass(),
                static fn (): DemoAiExtension => throw new \RuntimeException('boom'),
            ]]],
            'vendor' => ['rogue' => ['ai' => ['extensions' => [new RogueAiExtension(), new DemoAiExtension()]]]],
        ]);

        $codes = array_map(static fn ($extension): string => $extension->pluginCode(), $catalog->extensions);
        self::assertSame(['sand-demo', 'rogue'], $codes, '只收实例与闭包工厂；类名字符串、非扩展对象、抛错工厂与重复标识都被跳过');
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
        $knowledge = new AiKnowledgeRegistry();
        $knowledge->register(new MemoryKnowledgeProvider('database'));

        return [$tools, new AiAgentRegistry($tools), $knowledge];
    }

    private function tool(string $name, string $permission, string $owner, AiToolTier $tier = AiToolTier::Read): AiToolSpec
    {
        return new AiToolSpec(
            $name,
            '测试工具',
            $tier,
            $permission,
            ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            null,
            new EchoToolHandler(),
            null,
            $owner,
        );
    }
}
