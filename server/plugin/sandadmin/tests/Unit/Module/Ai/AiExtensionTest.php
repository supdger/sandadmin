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
use Sandadmin\Tests\Support\Ai\LvxuAiExtension;
use Sandadmin\Tests\Support\Ai\MemoryKnowledgeProvider;
use Sandadmin\Tests\Support\Ai\RogueAiExtension;

final class AiExtensionTest extends TestCase
{
    public function testPluginRegistersToolsAgentAndKnowledgeEngine(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();

        $applied = (new AiExtensionCatalog([new LvxuAiExtension()]))->apply($tools, $agents, $knowledge);

        self::assertSame(['lvxu'], $applied);
        $tool = $tools->get('lvxu_case_lookup');
        self::assertInstanceOf(AiToolSpec::class, $tool);
        self::assertSame('lvxu', $tool->owner);
        self::assertSame(['party_name'], $tool->redactFields);
        $agent = $agents->get('lvxu.case_assistant');
        self::assertInstanceOf(AiAgentSpec::class, $agent);
        self::assertSame('lvxu', $agent->owner);
        self::assertSame(['lvxu:statute', 'lvxu:case'], $agent->knowledgeScopes);
        self::assertSame('deepseek-chat', $agent->model);
        self::assertTrue($knowledge->has('lvxu_vector'));
    }

    public function testInvalidExtensionIsSkippedWithoutPartialRegistration(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();

        $applied = (new AiExtensionCatalog([new LvxuAiExtension(), new RogueAiExtension()]))->apply($tools, $agents, $knowledge);

        self::assertSame(['lvxu'], $applied, '越权插件被整体跳过，其他插件照常登记');
        self::assertNull($tools->get('rogue_probe'), '整批校验失败时合法工具也不能半登记');
        self::assertNull($agents->get('rogue.thief'));
    }

    public function testToolNameMustCarryPluginPrefix(): void
    {
        $registrar = new AiExtensionRegistrar('lvxu');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('case_lookup', 'lvxu:case:index', 'lvxu'));
    }

    public function testToolPermissionDomainMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('lvxu');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('lvxu_users', 'system:user:index', 'lvxu'));
    }

    public function testToolOwnerMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('lvxu');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->tool($this->tool('lvxu_case', 'lvxu:case:index', AiToolSpec::HOST_OWNER));
    }

    public function testHostCodeIsReserved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AiExtensionRegistrar('sandadmin');
    }

    public function testPluginCannotShadowHostTool(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $tools->register($this->tool('lvxu_dup', 'lvxu:case:index', 'lvxu'));
        $registrar = new AiExtensionRegistrar('lvxu');
        $registrar->tool($this->tool('lvxu_dup', 'lvxu:case:index', 'lvxu'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testAgentCannotExceedItsTierCeiling(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('lvxu');
        $registrar->tool($this->tool('lvxu_case_close', 'lvxu:case:update', 'lvxu', AiToolTier::Write));
        $registrar->agent(new AiAgentSpec('lvxu.closer', '结案助手', '结案', ['lvxu_case_close'], 'lvxu:assistant:chat'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testAgentMayOptIntoWriteTierButNeverHighRisk(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('lvxu');
        $registrar->tool($this->tool('lvxu_note_add', 'lvxu:note:create', 'lvxu', AiToolTier::Write));
        $registrar->agent(new AiAgentSpec('lvxu.writer', '记录助手', '写备注', ['lvxu_note_add'], 'lvxu:assistant:chat', AiToolTier::Write));
        $registrar->commit($tools, $agents, $knowledge);
        self::assertNotNull($agents->get('lvxu.writer'));

        $this->expectException(\InvalidArgumentException::class);
        new AiAgentSpec('lvxu.danger', '高危', '高危', [], 'lvxu:assistant:chat', AiToolTier::HighRisk);
    }

    public function testAgentKeyPrefixMustEqualPluginCode(): void
    {
        $registrar = new AiExtensionRegistrar('lvxu');

        $this->expectException(\InvalidArgumentException::class);
        $registrar->agent(new AiAgentSpec('other.assistant', '助手', '提示词', [], 'lvxu:assistant:chat'));
    }

    public function testDuplicateKnowledgeEngineIsRejected(): void
    {
        [$tools, $agents, $knowledge] = $this->registries();
        $registrar = new AiExtensionRegistrar('lvxu');
        $registrar->knowledgeProvider(new MemoryKnowledgeProvider('database'));

        $this->expectException(\InvalidArgumentException::class);
        $registrar->commit($tools, $agents, $knowledge);
    }

    public function testCatalogCollectsWebmanPluginConfigAndSkipsInvalidClasses(): void
    {
        $catalog = AiExtensionCatalog::fromPluginConfig([
            'sandadmin' => ['ai' => ['extensions' => []], 'app' => ['debug' => false]],
            'lvxu' => ['ai' => ['extensions' => [
                static fn (): LvxuAiExtension => new LvxuAiExtension(),
                LvxuAiExtension::class,
                static fn (): \stdClass => new \stdClass(),
                static fn (): LvxuAiExtension => throw new \RuntimeException('boom'),
            ]]],
            'vendor' => ['rogue' => ['ai' => ['extensions' => [new RogueAiExtension(), new LvxuAiExtension()]]]],
        ]);

        $codes = array_map(static fn ($extension): string => $extension->pluginCode(), $catalog->extensions);
        self::assertSame(['lvxu', 'rogue'], $codes, '只收实例与闭包工厂；类名字符串、非扩展对象、抛错工厂与重复标识都被跳过');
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
