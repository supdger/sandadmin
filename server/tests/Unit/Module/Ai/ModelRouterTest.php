<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Ai;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiProviderException;
use Sandadmin\Domain\Ai\AiProviderKind;
use Sandadmin\Domain\Ai\AiProviderSpec;
use Sandadmin\Domain\Ai\AiResult;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiRouteBook;
use Sandadmin\Domain\Ai\AiRouteCandidate;
use Sandadmin\Domain\Ai\AiRouter;
use Sandadmin\Domain\Ai\AiProviderRegistry;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Tests\Support\Ai\FakeProvider;
use Sandadmin\Tests\Support\Ai\MemoryUsageRecorder;

final class ModelRouterTest extends TestCase
{
    public function testFallbackRecordsBothAttempts(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushError(new AiProviderException('上游超时', AiProviderException::TIMEOUT));
        $second->pushResult($this->aiResult('backup', 100, 50));

        $result = $router->invoke($this->invocation(), $recorder);

        self::assertSame('backup', $result->provider);
        self::assertSame(200, $result->usage->costMicros);
        self::assertSame(123, $first->calls()[0]->timeoutMs);
        self::assertSame(30000, $second->calls()[0]->timeoutMs);
        self::assertCount(2, $recorder->records());
        self::assertFalse($recorder->records()[0]->succeeded);
        self::assertSame(AiProviderException::TIMEOUT, $recorder->records()[0]->failureKind);
        self::assertTrue($recorder->records()[1]->succeeded);
        self::assertSame(200, $recorder->records()[1]->usage->costMicros);
    }

    public function testFailureOutsideFallbackPolicyStopsChain(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushError(new AiProviderException('响应契约错误', AiProviderException::CONTRACT));

        try {
            $router->invoke($this->invocation(), $recorder);
            self::fail('契约错误不允许回退时应抛出');
        } catch (AiException $error) {
            self::assertSame('AI_PROVIDER_FAILED', $error->errorCode());
        }
        self::assertSame([], $second->calls());
        self::assertCount(1, $recorder->records());
    }

    public function testExhaustedRouteReportsFailure(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushError(new AiProviderException('上游超时', AiProviderException::TIMEOUT));
        $second->pushError(new AiProviderException('上游故障', AiProviderException::PROVIDER));

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI 路由候选全部失败');
        try {
            $router->invoke($this->invocation(), $recorder);
        } finally {
            self::assertCount(2, $recorder->records());
        }
    }

    public function testMissingRouteFailsClosed(): void
    {
        [, , $router, $recorder] = $this->chain();

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI 场景没有配置模型路由');
        $router->invoke(AiInvocation::chat(1, 'missing', [new AiMessage(AiRole::User, '你好')], 10, 'req-missing'), $recorder);
    }

    public function testInvalidStructuredResultCanFallback(): void
    {
        [$first, $second, , $recorder] = $this->chain();
        $registry = new AiProviderRegistry();
        $registry->register($first);
        $registry->register($second);
        $router = new AiRouter($registry, new AiRouteBook([
            'answer' => [
                new AiRouteCandidate('primary', 1000, [AiProviderException::CONTRACT]),
                new AiRouteCandidate('backup'),
            ],
        ]));
        $first->pushResult($this->aiResult('primary', 10, 5, ['wrong' => 1]));
        $second->pushResult($this->aiResult('backup', 10, 5, ['answer' => 'yes']));

        $result = $router->invoke(AiInvocation::structured(
            1,
            'answer',
            [new AiMessage(AiRole::User, '请回答')],
            $this->outputSchema(),
            20,
            'req-structured',
        ), $recorder);

        self::assertSame('backup', $result->provider);
        self::assertSame(['answer' => 'yes'], $result->structured);
        self::assertCount(2, $recorder->records());
        self::assertSame(AiProviderException::CONTRACT, $recorder->records()[0]->failureKind);
    }

    public function testMismatchedResultOperationStopsChain(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushResult(new AiResult(
            AiOperation::Structured,
            '回答',
            new AiUsage(10, 5),
            'primary',
            'model-a',
            ['answer' => 'yes'],
        ));

        try {
            $router->invoke($this->invocation(), $recorder);
            self::fail('结果操作不一致应按契约错误拒绝');
        } catch (AiException $error) {
            self::assertSame('AI_PROVIDER_FAILED', $error->errorCode());
        }
        self::assertSame([], $second->calls());
        self::assertSame(AiProviderException::CONTRACT, $recorder->records()[0]->failureKind);
    }

    public function testZeroUsageResultIsContractFailure(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushResult($this->aiResult('primary', 0, 0));

        try {
            $router->invoke($this->invocation(), $recorder);
            self::fail('零用量成功结果应按契约错误拒绝');
        } catch (AiException $error) {
            self::assertSame('AI_PROVIDER_FAILED', $error->errorCode());
        }
        self::assertSame([], $second->calls());
        self::assertSame(AiProviderException::CONTRACT, $recorder->records()[0]->failureKind);
    }

    public function testCompletionOverHardLimitIsContractFailure(): void
    {
        [$first, $second, $router, $recorder] = $this->chain();
        $first->pushResult($this->aiResult('primary', 10, 51));

        try {
            $router->invoke($this->invocation(), $recorder);
            self::fail('超过输出硬上限的成功结果应按契约错误拒绝');
        } catch (AiException $error) {
            self::assertSame('AI_PROVIDER_FAILED', $error->errorCode());
        }
        self::assertSame([], $second->calls());
        self::assertSame(AiProviderException::CONTRACT, $recorder->records()[0]->failureKind);
    }

    public function testEstimateUsesHighestCandidateCost(): void
    {
        [, , $router] = $this->chain();

        $estimate = $router->estimateCost('answer', 100, 50);

        self::assertSame(150, $estimate->totalTokens());
        self::assertSame(200, $estimate->costMicros);
    }

    /**
     * @return array{FakeProvider, FakeProvider, AiRouter, MemoryUsageRecorder}
     */
    private function chain(): array
    {
        $first = new FakeProvider($this->spec('primary'));
        $second = new FakeProvider($this->spec('backup'));
        $registry = new AiProviderRegistry();
        $registry->register($first);
        $registry->register($second);
        $routes = new AiRouteBook([
            'answer' => [
                new AiRouteCandidate('primary', 123, [AiProviderException::TIMEOUT, AiProviderException::TRANSPORT]),
                new AiRouteCandidate('backup'),
            ],
        ]);
        $recorder = new MemoryUsageRecorder();

        return [$first, $second, new AiRouter($registry, $routes), $recorder];
    }

    private function spec(string $name): AiProviderSpec
    {
        return new AiProviderSpec(
            $name,
            AiProviderKind::OpenAi,
            'model-a',
            'https://provider.example',
            1000000,
            2000000,
        );
    }

    private function invocation(): AiInvocation
    {
        return AiInvocation::chat(1, 'answer', [new AiMessage(AiRole::User, '你好')], 50, 'req-route');
    }

    /** @param array<string, mixed>|null $structured */
    private function aiResult(string $provider, int $prompt, int $completion, ?array $structured = null): AiResult
    {
        return new AiResult(
            $structured === null ? AiOperation::Chat : AiOperation::Structured,
            '回答',
            new AiUsage($prompt, $completion),
            $provider,
            'model-a',
            $structured,
        );
    }

    /** @return array<string, mixed> */
    private function outputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['answer'],
            'properties' => [
                'answer' => ['type' => 'string'],
            ],
        ];
    }
}
