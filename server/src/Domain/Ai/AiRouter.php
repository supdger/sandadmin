<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 按场景顺序尝试候选供应商；是否回退由候选显式声明，计量覆盖成功与失败尝试。 */
final readonly class AiRouter
{
    private const MICROS_PER_MILLION = 1000000;

    public function __construct(
        private AiProviderRegistry $providers,
        private AiRouteBook $routes,
    ) {
    }

    /** @throws AiException 路由不存在、候选配置错误或全部候选失败 */
    public function invoke(AiInvocation $invocation, AiUsageRecorder $recorder): AiResult
    {
        $candidates = $this->routes->candidates($invocation->scene);
        if ($candidates === []) {
            throw new AiException('AI 场景没有配置模型路由', 'AI_ROUTE_MISSING');
        }
        $failures = [];
        foreach ($candidates as $candidate) {
            $provider = $this->providers->get($candidate->provider);
            $started = microtime(true);
            try {
                $result = $this->attempt($provider, $candidate, $invocation);
                $latencyMs = (int) round((microtime(true) - $started) * 1000);
                $spec = $provider->profile();
                $recorder->record(new AiUsageRecord(
                    $invocation->orgId,
                    $invocation->scene,
                    $invocation->operation,
                    $spec->name,
                    $spec->model,
                    $result->usage,
                    $latencyMs,
                    true,
                    null,
                    $invocation->requestId,
                ));

                return $result;
            } catch (AiProviderException $error) {
                $latencyMs = (int) round((microtime(true) - $started) * 1000);
                $spec = $provider->profile();
                $recorder->record(new AiUsageRecord(
                    $invocation->orgId,
                    $invocation->scene,
                    $invocation->operation,
                    $spec->name,
                    $spec->model,
                    new AiUsage(0, 0, 0, $spec->currency),
                    $latencyMs,
                    false,
                    $error->failureKind(),
                    $invocation->requestId,
                ));
                $failures[] = $spec->name . ':' . $error->failureKind();
                if (in_array($error->failureKind(), $candidate->fallbackOn, true)) {
                    continue;
                }

                throw new AiException('AI 供应商调用失败且该失败不允许回退', 'AI_PROVIDER_FAILED', $error);
            }
        }

        throw new AiException('AI 路由候选全部失败：' . implode(',', $failures), 'AI_ROUTE_EXHAUSTED');
    }

    /** 用候选链中的最高费率估算成本；同一路由内币种必须一致，否则配置 fail-closed。 */
    public function estimateCost(string $scene, int $promptTokens, int $completionTokens): AiUsage
    {
        if ($promptTokens < 0 || $completionTokens < 0) {
            throw new \InvalidArgumentException('估算 Token 不能为负数');
        }
        $candidates = $this->routes->candidates($scene);
        if ($candidates === []) {
            throw new AiException('AI 场景没有配置模型路由', 'AI_ROUTE_MISSING');
        }
        $first = true;
        $currency = 'USD';
        $highest = 0;
        foreach ($candidates as $candidate) {
            $spec = $this->providers->get($candidate->provider)->profile();
            if ($first) {
                $currency = $spec->currency;
                $first = false;
            } elseif ($currency !== $spec->currency) {
                throw new AiException('同一 AI 路由内的成本币种不一致', 'AI_ROUTE_CONFIG');
            }
            $cost = $this->costOf(new AiUsage($promptTokens, $completionTokens, 0, $spec->currency), $spec);
            $highest = max($highest, $cost);
        }

        return new AiUsage($promptTokens, $completionTokens, $highest, $currency);
    }

    /** 串行回退的最坏耗时；用于配额租约覆盖整条候选链。 */
    public function totalTimeoutMs(string $scene): int
    {
        $total = 0;
        foreach ($this->routes->candidates($scene) as $candidate) {
            $total += $candidate->timeoutMs;
        }

        return $total;
    }

    private function attempt(AiProviderInterface $provider, AiRouteCandidate $candidate, AiInvocation $invocation): AiResult
    {
        $spec = $provider->profile();
        if (!$spec->supports($invocation->operation)) {
            throw new AiProviderException('供应商不支持该 AI 操作', AiProviderException::UNSUPPORTED);
        }
        $result = $provider->invoke($invocation->withTimeout($candidate->timeoutMs));
        if ($result->operation !== $invocation->operation) {
            throw new AiProviderException('供应商结果操作与调用契约不一致', AiProviderException::CONTRACT);
        }
        if ($result->provider !== $spec->name || $result->model !== $spec->model) {
            throw new AiProviderException('供应商结果身份与登记契约不一致', AiProviderException::CONTRACT);
        }
        if ($result->usage->currency !== $spec->currency) {
            throw new AiProviderException('供应商结果币种与登记契约不一致', AiProviderException::CONTRACT);
        }
        if ($result->usage->totalTokens() === 0) {
            throw new AiProviderException('供应商结果缺少 Token 用量', AiProviderException::CONTRACT);
        }
        if ($result->usage->completionTokens > $invocation->maxOutputTokens) {
            throw new AiProviderException('供应商结果超过输出 Token 硬上限', AiProviderException::CONTRACT);
        }
        if ($invocation->operation === AiOperation::Structured) {
            if ($result->structured === null) {
                throw new AiProviderException('结构化结果缺少结构化数据', AiProviderException::CONTRACT);
            }
            if ($invocation->outputSchema !== null && AiSchemaValidator::validate($invocation->outputSchema, $result->structured) !== []) {
                throw new AiProviderException('结构化结果不符合输出 Schema', AiProviderException::CONTRACT);
            }
        }
        $cost = $this->costOf($result->usage, $spec);

        return $result->withUsage($result->usage->withCost($cost));
    }

    private function costOf(AiUsage $usage, AiProviderSpec $spec): int
    {
        $input = intdiv($usage->promptTokens * $spec->inputCostMicros + self::MICROS_PER_MILLION - 1, self::MICROS_PER_MILLION);
        $output = intdiv($usage->completionTokens * $spec->outputCostMicros + self::MICROS_PER_MILLION - 1, self::MICROS_PER_MILLION);

        return $input + $output;
    }
}
