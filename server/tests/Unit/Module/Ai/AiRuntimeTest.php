<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiOrgBook;
use Sandadmin\Domain\Ai\AiOrgConfig;
use Sandadmin\Domain\Ai\AiPromptRenderer;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderRegistry;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiResult;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiRouteBook;
use Sandadmin\Domain\Ai\AiRouteCandidate;
use Sandadmin\Domain\Ai\AiRouter;
use Sandadmin\Domain\Ai\AiTemplate;
use Sandadmin\Domain\Ai\AiTemplateRef;
use Sandadmin\Domain\Ai\AiTemplateRegistry;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Module\Ai\AiRuntime;
use Sandadmin\Tests\Support\Ai\ArrayContextStore;
use Sandadmin\Tests\Support\Ai\FakeProvider;
use Sandadmin\Tests\Support\Ai\MemoryQuotaStore;
use Sandadmin\Tests\Support\Ai\MemoryUsageRecorder;
use Sandadmin\Tests\Support\FixedClock;

final class AiRuntimeTest extends TestCase
{
    public function testRuntimeSettlesActualUsageAndCapsOutput(): void
    {
        [$runtime, $provider, $quota, $store] = $this->runtime();
        $provider->pushResult($this->aiResult(10, 5));

        $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 50, 'req-ai');

        self::assertSame('回答', $result->content);
        self::assertSame(15, $result->usage->costMicros);
        self::assertSame(20, $provider->calls()[0]->maxOutputTokens);
        self::assertSame(['tokens' => 15, 'cost' => 15], $quota->usage(1, '2026-11'));
        self::assertSame([], $store->keys());
        $runtime->assertClean();
    }

    public function testTemplateIsRenderedAsSystemInstruction(): void
    {
        [$runtime, $provider] = $this->runtime();
        $provider->pushResult($this->aiResult(10, 5));

        $runtime->chat(
            1,
            'answer',
            [new AiMessage(AiRole::User, 'hello')],
            10,
            'req-ai-template',
            new AiTemplateRef('answer', 1),
            ['role' => '助手'],
        );

        $messages = $provider->calls()[0]->messages;
        self::assertSame(AiRole::System, $messages[0]->role);
        self::assertSame('你是助手', $messages[0]->content);
        self::assertSame('hello', $messages[1]->content);
    }

    public function testOrgQuotaIsIsolated(): void
    {
        [$runtime, $provider, $quota] = $this->runtime(20, 100);
        $provider->pushResult($this->aiResult(10, 5));

        try {
            $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-org-one');
            self::fail('组织一配额不足时应失败');
        } catch (AiException $error) {
            self::assertSame('AI_QUOTA_EXCEEDED', $error->errorCode());
        }

        $result = $runtime->chat(2, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-org-two');

        self::assertSame('回答', $result->content);
        self::assertSame(['tokens' => 0, 'cost' => 0], $quota->usage(1, '2026-11'));
        self::assertSame(['tokens' => 15, 'cost' => 15], $quota->usage(2, '2026-11'));
    }

    public function testFailureReleasesQuotaAndCleansScope(): void
    {
        [$runtime, $provider, $quota, $store] = $this->runtime();
        $provider->pushError(new AiProviderException('上游超时', AiProviderException::TIMEOUT));

        try {
            $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-ai-fail');
            self::fail('供应商失败时应抛出');
        } catch (AiException $error) {
            self::assertSame('AI_ROUTE_EXHAUSTED', $error->errorCode());
        }

        self::assertSame(['tokens' => 0, 'cost' => 0], $quota->usage(1, '2026-11'));
        self::assertSame([], $store->keys());
        $runtime->assertClean();
    }

    public function testUnknownOrgFailsBeforeProviderCall(): void
    {
        [$runtime, $provider, , $store] = $this->runtime();

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('该组织未启用 SandAI');
        try {
            $runtime->chat(99, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-org-missing');
        } finally {
            self::assertSame([], $provider->calls());
            self::assertSame([], $store->keys());
        }
    }

    /**
     * @return array{AiRuntime, FakeProvider, MemoryQuotaStore, ArrayContextStore}
     */
    private function runtime(int $firstQuota = 100, int $secondQuota = 100): array
    {
        $provider = new FakeProvider(new AiProviderSpec(
            'primary',
            AiProviderKind::OpenAi,
            'model-a',
            'https://provider.example',
            1000000,
            1000000,
        ));
        $registry = new AiProviderRegistry();
        $registry->register($provider);
        $routes = new AiRouteBook(['answer' => [new AiRouteCandidate('primary')]]);
        $templates = new AiTemplateRegistry();
        $templates->register(new AiTemplate('answer', 1, '你是{{role}}'));
        $quota = new MemoryQuotaStore();
        $store = new ArrayContextStore();
        $orgs = new AiOrgBook([
            new AiOrgConfig(1, true, 100, 20, $firstQuota, 0),
            new AiOrgConfig(2, true, 100, 20, $secondQuota, 0),
        ]);
        $runtime = new AiRuntime(
            new AiRouter($registry, $routes),
            new AiContextEngine(),
            new AiPromptRenderer(),
            $templates,
            $orgs,
            $quota,
            new MemoryUsageRecorder(),
            $store,
            new FixedClock(),
        );

        return [$runtime, $provider, $quota, $store];
    }

    private function aiResult(int $prompt, int $completion): AiResult
    {
        return new AiResult(
            AiOperation::Chat,
            '回答',
            new AiUsage($prompt, $completion),
            'primary',
            'model-a',
        );
    }
}
