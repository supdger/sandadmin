<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiDigest;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolPolicy;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;

final class AiToolPolicyTest extends TestCase
{
    public function testToolOutsideAgentWhitelistIsRejectedBeforeExecution(): void
    {
        [$sandbox, $handler, $audit] = $this->sandbox();

        $outcome = $sandbox->invoke($this->context(), 'lvxu_note_add', ['case_no' => 'A1'], null, new AiToolPolicy(['lvxu_case_lookup'], AiToolTier::Write));

        self::assertSame('AI_TOOL_NOT_ALLOWED', $outcome->errorCode);
        self::assertSame([], $handler->calls());
        self::assertCount(1, $audit->events(), '被策略拒绝的调用也要留审计');
    }

    public function testWriteToolAboveTierCeilingIsRejected(): void
    {
        [$sandbox, $handler] = $this->sandbox();

        $outcome = $sandbox->invoke($this->context(), 'lvxu_note_add', ['case_no' => 'A1'], null, new AiToolPolicy(null, AiToolTier::Read));

        self::assertSame('AI_TOOL_TIER_FORBIDDEN', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testPolicyNeverBypassesPermissionCheck(): void
    {
        [$sandbox, $handler] = $this->sandbox(false);

        $outcome = $sandbox->invoke($this->context(), 'lvxu_case_lookup', ['case_no' => 'A1'], null, new AiToolPolicy(['lvxu_case_lookup'], AiToolTier::Write));

        self::assertSame('AI_TOOL_FORBIDDEN', $outcome->errorCode);
        self::assertSame([], $handler->calls());
    }

    public function testDeclaredRedactFieldsAreMaskedInOutputAndAuditDigest(): void
    {
        [$sandbox, , $audit] = $this->sandbox();

        $outcome = $sandbox->invoke($this->context(), 'lvxu_case_lookup', ['case_no' => 'A1', 'party_name' => '张三'], null, new AiToolPolicy(['lvxu_case_lookup'], AiToolTier::Read));

        self::assertTrue($outcome->succeeded());
        self::assertSame(AiRedactor::PLACEHOLDER, $outcome->output['party_name']);
        self::assertSame('客户电话 ' . AiRedactor::PLACEHOLDER, $outcome->output['client_phone'], '通用文本规则照常生效，手机号被脱敏');
        self::assertSame(AiRedactor::PLACEHOLDER, $outcome->input['party_name']);
        $events = $audit->events();
        self::assertSame(
            AiDigest::ofArguments(['case_no' => 'A1', 'party_name' => AiRedactor::PLACEHOLDER]),
            $events[0]->inputDigest,
            '审计摘要必须基于脱敏后的参数，不能对原文求摘要',
        );
    }

    public function testTierOrderIsReadWriteHighRisk(): void
    {
        self::assertTrue(AiToolTier::Write->allows(AiToolTier::Read));
        self::assertFalse(AiToolTier::Read->allows(AiToolTier::Write));
        self::assertFalse(AiToolTier::Write->allows(AiToolTier::HighRisk));
    }

    /** @return array{AiToolSandbox, EchoToolHandler, MemoryToolAudit} */
    private function sandbox(bool $granted = true): array
    {
        $probe = new FakePermissionProbe();
        $probe->addMember(1, 7);
        if ($granted) {
            $probe->grant(1, 7, 'lvxu:case:index');
            $probe->grant(1, 7, 'lvxu:note:create');
        }
        $handler = new EchoToolHandler(['client_phone' => '客户电话 13800001111']);
        $schema = [
            'type' => 'object',
            'properties' => ['case_no' => ['type' => 'string'], 'party_name' => ['type' => 'string']],
            'required' => ['case_no'],
            'additionalProperties' => false,
        ];
        $registry = new AiToolRegistry();
        $registry->register(new AiToolSpec('lvxu_case_lookup', '案卷查询', AiToolTier::Read, 'lvxu:case:index', $schema, null, $handler, null, 'lvxu', '', ['party_name']));
        $registry->register(new AiToolSpec('lvxu_note_add', '添加备注', AiToolTier::Write, 'lvxu:note:create', $schema, null, $handler, null, 'lvxu'));
        $audit = new MemoryToolAudit();

        return [new AiToolSandbox($registry, $probe, new AiRedactor(), null, $audit), $handler, $audit];
    }

    private function context(): AiToolContext
    {
        return new AiToolContext(1, 7, 'req-policy', 'lvxu.case_assistant', ['lvxu:statute']);
    }
}
