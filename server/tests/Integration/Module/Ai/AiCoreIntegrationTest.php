<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiConfirmationIssuer;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiOrgBook;
use Sandadmin\Domain\Ai\AiOrgConfig;
use Sandadmin\Domain\Ai\AiPromptRenderer;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderRegistry;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiRedactor;
use Sandadmin\Domain\Ai\AiResult;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiRouteBook;
use Sandadmin\Domain\Ai\AiRouteCandidate;
use Sandadmin\Domain\Ai\AiRouter;
use Sandadmin\Domain\Ai\AiTemplateRegistry;
use Sandadmin\Domain\Ai\AiToolContext;
use Sandadmin\Domain\Ai\AiToolRegistry;
use Sandadmin\Domain\Ai\AiToolSandbox;
use Sandadmin\Domain\Ai\AiToolSpec;
use Sandadmin\Domain\Ai\AiToolTier;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Module\Ai\AiRuntime;
use Sandadmin\Tests\Support\Ai\ArrayContextStore;
use Sandadmin\Tests\Support\Ai\EchoToolHandler;
use Sandadmin\Tests\Support\Ai\FakePermissionProbe;
use Sandadmin\Tests\Support\Ai\FakeProvider;
use Sandadmin\Tests\Support\Ai\MemoryConfirmationStore;
use Sandadmin\Tests\Support\Ai\MemoryQuotaStore;
use Sandadmin\Tests\Support\Ai\MemoryToolAudit;
use Sandadmin\Tests\Support\Ai\MemoryUsageRecorder;
use Sandadmin\Tests\Support\FixedClock;

final class AiCoreIntegrationTest extends TestCase
{
    public function testRuntimeAndGateWorkTogether(): void
    {
        $clock = new FixedClock();
        $first = new FakeProvider($this->spec('primary'));
        $second = new FakeProvider($this->spec('backup'));
        $registry = new AiProviderRegistry();
        $registry->register($first);
        $registry->register($second);
        $quota = new MemoryQuotaStore();
        $context = new ArrayContextStore();
        $recorder = new MemoryUsageRecorder();
        $runtime = new AiRuntime(
            new AiRouter($registry, new AiRouteBook([
                'answer' => [
                    new AiRouteCandidate('primary', 1000, [AiProviderException::TIMEOUT]),
                    new AiRouteCandidate('backup'),
                ],
            ])),
            new AiContextEngine(),
            new AiPromptRenderer(),
            new AiTemplateRegistry(),
            new AiOrgBook([new AiOrgConfig(1, true, 200, 20, 1000, 0, 'USD')]),
            $quota,
            $recorder,
            $context,
            $clock,
        );
        $first->pushError(new AiProviderException('上游超时', AiProviderException::TIMEOUT));
        $second->pushResult(new AiResult(
            AiOperation::Chat,
            '回答',
            new AiUsage(10, 5),
            'backup',
            'model-a',
        ));

        $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-integration');

        $probe = new FakePermissionProbe();
        $probe->addMember(1, 7);
        $probe->grant(1, 7, 'ai:tool:run');
        $handler = new EchoToolHandler();
        $tools = new AiToolRegistry();
        $tools->register(new AiToolSpec(
            'danger',
            '高危写入',
            AiToolTier::HighRisk,
            'ai:tool:run',
            [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string', 'minLength' => 1]],
            ],
            null,
            $handler,
        ));
        $issuer = new AiConfirmationIssuer(str_repeat('s', 32), new MemoryConfirmationStore(), $clock);
        $sandbox = new AiToolSandbox($tools, $probe, new AiRedactor(), $issuer, new MemoryToolAudit());
        $toolContext = new AiToolContext(1, 7, 'req-integration-tool');
        $arguments = ['name' => '写入目标'];
        $blocked = $sandbox->invoke($toolContext, 'danger', $arguments);
        $allowed = $sandbox->invoke($toolContext, 'danger', $arguments, $issuer->issue($toolContext, 'danger', $arguments));

        self::assertSame('backup', $result->provider);
        self::assertSame(15, $result->usage->costMicros);
        self::assertSame(2, count($recorder->records()));
        self::assertSame(['tokens' => 15, 'cost' => 15], $quota->usage(1, '2026-11'));
        self::assertSame([], $context->keys());
        self::assertSame('AI_CONFIRMATION_REQUIRED', $blocked->errorCode);
        self::assertTrue($allowed->succeeded());
        self::assertCount(1, $handler->calls());
    }

    private function spec(string $name): AiProviderSpec
    {
        return new AiProviderSpec(
            $name,
            AiProviderKind::OpenAi,
            'model-a',
            'https://provider.example',
            1000000,
            1000000,
        );
    }
}
