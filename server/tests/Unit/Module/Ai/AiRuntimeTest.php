<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiInvocation;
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
use Sandadmin\Tests\Support\Ai\CallbackProvider;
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

    public function testNestedInvocationRestoresOuterScope(): void
    {
        $store = new ArrayContextStore();
        $provider = new CallbackProvider(new AiProviderSpec(
            'primary',
            AiProviderKind::OpenAi,
            'model-a',
            'https://provider.example',
            1000000,
            1000000,
        ), static function (): AiResult {
            throw new \RuntimeException('嵌套测试回调尚未装配');
        });
        $registry = new AiProviderRegistry();
        $registry->register($provider);
        $quota = new MemoryQuotaStore();
        $runtime = new AiRuntime(
            new AiRouter($registry, new AiRouteBook(['answer' => [new AiRouteCandidate('primary')]])),
            new AiContextEngine(),
            new AiPromptRenderer(),
            new AiTemplateRegistry(),
            new AiOrgBook([new AiOrgConfig(1, true, 100, 20, 100, 0, 'USD')]),
            $quota,
            new MemoryUsageRecorder(),
            $store,
            new FixedClock(),
        );
        $provider->setCallback(function (AiInvocation $invocation) use ($runtime, $store): AiResult {
            if ($invocation->requestId === 'outer') {
                $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'inner')], 20, 'inner');
                self::assertSame(1, $store->get('ai.runtime.org'));
                self::assertSame('outer', $store->get('ai.runtime.request'));
            }

            return $this->aiResult(10, 5);
        });

        $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'outer')], 20, 'outer');

        self::assertSame('回答', $result->content);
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

    public function testSettlementCannotExceedReservedEstimate(): void
    {
        [$runtime, $provider, $quota] = $this->runtime();
        $provider->pushResult($this->aiResult(100, 5));

        $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-ai-overage');

        self::assertSame(105, $result->usage->totalTokens());
        self::assertSame(105, $result->usage->costMicros);
        self::assertSame(['tokens' => 26, 'cost' => 26], $quota->usage(1, '2026-11'));
    }

    public function testRouteCurrencyMustMatchOrgQuotaCurrency(): void
    {
        [$runtime, $provider, $quota] = $this->runtime(100, 100, 'EUR');

        try {
            $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-ai-currency');
            self::fail('路由币种与组织配额币种不一致时应失败');
        } catch (AiException $error) {
            self::assertSame('AI_CURRENCY_MISMATCH', $error->errorCode());
        }
        self::assertSame([], $provider->calls());
        self::assertSame(['tokens' => 0, 'cost' => 0], $quota->usage(1, '2026-11'));
    }

    public function testFreeSuccessfulCandidateDoesNotConsumePaidCostEstimate(): void
    {
        $free = new FakeProvider(new AiProviderSpec('free', AiProviderKind::Local, 'model-a', 'http://127.0.0.1:11434', 0, 0));
        $paid = new FakeProvider(new AiProviderSpec('paid', AiProviderKind::OpenAi, 'model-a', 'https://provider.example', 1000000, 1000000));
        $registry = new AiProviderRegistry();
        $registry->register($free);
        $registry->register($paid);
        $router = new AiRouter($registry, new AiRouteBook(['answer' => [new AiRouteCandidate('free'), new AiRouteCandidate('paid')]]));
        $templates = new AiTemplateRegistry();
        $quota = new MemoryQuotaStore();
        $runtime = new AiRuntime(
            $router,
            new AiContextEngine(),
            new AiPromptRenderer(),
            $templates,
            new AiOrgBook([new AiOrgConfig(1, true, 100, 20, 100, 100, 'USD')]),
            $quota,
            new MemoryUsageRecorder(),
            new ArrayContextStore(),
            new FixedClock(),
        );
        $free->pushResult($this->aiResult(10, 5, 'free'));

        $result = $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-ai-free');

        self::assertSame(0, $result->usage->costMicros);
        self::assertSame(['tokens' => 15, 'cost' => 0], $quota->usage(1, '2026-11'));
        self::assertSame([], $paid->calls());
    }

    public function testQuotaLeaseCoversSerialFallbackTimeouts(): void
    {
        [$runtime, $provider, $quota] = $this->runtime(candidates: [
            new AiRouteCandidate('primary', timeoutMs: 120000),
            new AiRouteCandidate('primary', timeoutMs: 120000),
        ]);
        $provider->pushResult($this->aiResult(10, 5));

        $runtime->chat(1, 'answer', [new AiMessage(AiRole::User, 'hello')], 20, 'req-ai-lease');

        self::assertSame(270, $quota->lastLeaseSeconds);
    }

    /**
     * @param list<AiRouteCandidate>|null $candidates
     * @return array{AiRuntime, FakeProvider, MemoryQuotaStore, ArrayContextStore}
     */
    private function runtime(int $firstQuota = 100, int $secondQuota = 100, string $providerCurrency = 'USD', ?array $candidates = null): array
    {
        $provider = new FakeProvider(new AiProviderSpec(
            'primary',
            AiProviderKind::OpenAi,
            'model-a',
            'https://provider.example',
            1000000,
            1000000,
            $providerCurrency,
        ));
        $registry = new AiProviderRegistry();
        $registry->register($provider);
        $routes = new AiRouteBook(['answer' => $candidates ?? [new AiRouteCandidate('primary')]]);
        $templates = new AiTemplateRegistry();
        $templates->register(new AiTemplate('answer', 1, '你是{{role}}'));
        $quota = new MemoryQuotaStore();
        $store = new ArrayContextStore();
        $orgs = new AiOrgBook([
            new AiOrgConfig(1, true, 100, 20, $firstQuota, 0, 'USD'),
            new AiOrgConfig(2, true, 100, 20, $secondQuota, 0, 'USD'),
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

    private function aiResult(int $prompt, int $completion, string $provider = 'primary'): AiResult
    {
        return new AiResult(
            AiOperation::Chat,
            '回答',
            new AiUsage($prompt, $completion),
            $provider,
            'model-a',
        );
    }
}
