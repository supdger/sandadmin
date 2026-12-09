<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiBudget;
use Sandadmin\Domain\Ai\AiContextEngine;
use Sandadmin\Domain\Ai\AiException;
use Sandadmin\Domain\Ai\AiInvocation;
use Sandadmin\Domain\Ai\AiMessage;
use Sandadmin\Domain\Ai\AiOperation;
use Sandadmin\Domain\Ai\AiOrgStore;
use Sandadmin\Domain\Ai\AiPromptRenderer;
use Sandadmin\Domain\Ai\AiQuotaLease;
use Sandadmin\Domain\Ai\AiQuotaStore;
use Sandadmin\Domain\Ai\AiResult;
use Sandadmin\Domain\Ai\AiRole;
use Sandadmin\Domain\Ai\AiRouter;
use Sandadmin\Domain\Ai\AiTemplateRef;
use Sandadmin\Domain\Ai\AiTemplateRegistry;
use Sandadmin\Domain\Ai\AiUsage;
use Sandadmin\Domain\Ai\AiUsageRecorder;
use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Task\Clock;

/**
 * SandAI 内置核心运行层入口：组织配置与配额 → 模板渲染 → 上下文裁剪 →
 * 模型路由 → 用量结算。请求 scoped 键写入后在本方法 finally 内立即清掉。
 */
final readonly class AiRuntime
{
    private const ORG_KEY = 'ai.runtime.org';
    private const SCENE_KEY = 'ai.runtime.scene';
    private const REQUEST_KEY = 'ai.runtime.request';

    public function __construct(
        private AiRouter $router,
        private AiContextEngine $contexts,
        private AiPromptRenderer $renderer,
        private AiTemplateRegistry $templates,
        private AiOrgStore $orgs,
        private AiQuotaStore $quotas,
        private AiUsageRecorder $recorder,
        private ContextStoreInterface $store,
        private Clock $clock,
    ) {
    }

    /**
     * @param list<AiMessage> $messages
     * @param array<string, string|int|float|bool> $variables
     */
    public function chat(int $orgId, string $scene, array $messages, int $maxOutputTokens, string $requestId, ?AiTemplateRef $template = null, array $variables = []): AiResult
    {
        return $this->invoke(AiInvocation::chat($orgId, $scene, $messages, $maxOutputTokens, $requestId), $template, $variables);
    }

    /** @param array<string, string|int|float|bool> $variables */
    public function completion(int $orgId, string $scene, string $prompt, int $maxOutputTokens, string $requestId, ?AiTemplateRef $template = null, array $variables = []): AiResult
    {
        return $this->invoke(AiInvocation::completion($orgId, $scene, $prompt, $maxOutputTokens, $requestId), $template, $variables);
    }

    /**
     * @param list<AiMessage> $messages
     * @param array<string, mixed> $outputSchema
     * @param array<string, string|int|float|bool> $variables
     */
    public function structured(int $orgId, string $scene, array $messages, array $outputSchema, int $maxOutputTokens, string $requestId, ?AiTemplateRef $template = null, array $variables = []): AiResult
    {
        return $this->invoke(AiInvocation::structured($orgId, $scene, $messages, $outputSchema, $maxOutputTokens, $requestId), $template, $variables);
    }

    /** 测试与请求收尾探针用：三个 runtime scoped 键必须已经清空。 */
    public function assertClean(): void
    {
        if ($this->store->has(self::ORG_KEY) || $this->store->has(self::SCENE_KEY) || $this->store->has(self::REQUEST_KEY)) {
            throw new AiException(ErrorText::detail('ai_runtime_residual_state'), 'AI_CONTEXT_RESIDUE');
        }
    }

    /**
     * @param array<string, string|int|float|bool> $variables
     */
    private function invoke(AiInvocation $invocation, ?AiTemplateRef $template, array $variables): AiResult
    {
        $previous = $this->scopeSnapshot();
        $this->store->set(self::ORG_KEY, $invocation->orgId);
        $this->store->set(self::SCENE_KEY, $invocation->scene);
        $this->store->set(self::REQUEST_KEY, $invocation->requestId);
        $lease = null;
        try {
            $config = $this->orgs->get($invocation->orgId);
            if ($config === null || !$config->enabled) {
                throw new AiException(ErrorText::detail('ai_org_disabled'), 'AI_ORG_DISABLED');
            }
            $capped = $invocation->withMaxOutput(min($invocation->maxOutputTokens, $config->reserveOutputTokens));
            $prepared = $this->prepare($capped, $template, $variables);
            $context = $this->contexts->fit($prepared->messages, new AiBudget($config->totalContextTokens, $config->reserveOutputTokens));
            $trimmed = $prepared->withMessages($context->messages);
            $estimate = $this->router->estimateCost($trimmed->scene, $context->inputTokens, $trimmed->maxOutputTokens);
            if ($estimate->currency !== $config->costCurrency) {
                throw new AiException(ErrorText::detail('ai_route_cost_currency_mismatch'), 'AI_CURRENCY_MISMATCH');
            }
            $lease = $this->quotas->reserve(
                $trimmed->orgId,
                $this->clock->now()->format('Y-m'),
                $estimate->totalTokens(),
                $estimate->costMicros,
                $config->periodTokenQuota,
                $config->costQuotaMicros,
                (int) ceil($this->router->totalTimeoutMs($trimmed->scene) / 1000) + 30,
            );
            $result = $this->router->invoke($trimmed, $this->recorder);
            $debit = $this->debitAmounts($result->usage, $estimate);
            $this->quotas->settle($lease, $debit['tokens'], $debit['cost']);

            return $result;
        } catch (\Throwable $error) {
            if ($lease instanceof AiQuotaLease) {
                try {
                    $this->quotas->release($lease);
                } catch (\Throwable) {
                    // 释放失败不覆盖原始错误；账本实现必须用过期 lease 兜底。
                }
            }

            throw $error;
        } finally {
            $this->restoreScope($previous);
        }
    }

    /**
     * @param array<string, string|int|float|bool> $variables
     */
    private function prepare(AiInvocation $invocation, ?AiTemplateRef $reference, array $variables): AiInvocation
    {
        if ($reference === null) {
            if ($variables !== []) {
                throw new AiException(ErrorText::detail('prompt_template_variables_without_template'), 'AI_TEMPLATE_VARIABLES');
            }

            return $invocation;
        }
        $template = $reference->version === null
            ? $this->templates->latest($reference->name)
            : $this->templates->get($reference->name, $reference->version);
        $rendered = $this->renderer->render($template, $variables);
        if ($invocation->operation === AiOperation::Completion) {
            return $invocation->withMessages([new AiMessage(AiRole::User, $rendered->content)]);
        }

        return $invocation->withMessages(array_merge([new AiMessage(AiRole::System, $rendered->content)], $invocation->messages));
    }

    /** @return array{tokens: int, cost: int} */
    private function debitAmounts(AiUsage $usage, AiUsage $estimate): array
    {
        return [
            'tokens' => min($usage->totalTokens(), $estimate->totalTokens()),
            'cost' => min($usage->costMicros, $estimate->costMicros),
        ];
    }

    /**
     * @return array<string, array{exists: bool, value: mixed}>
     */
    private function scopeSnapshot(): array
    {
        $snapshot = [];
        foreach ([self::ORG_KEY, self::SCENE_KEY, self::REQUEST_KEY] as $key) {
            $snapshot[$key] = ['exists' => $this->store->has($key), 'value' => $this->store->get($key)];
        }

        return $snapshot;
    }

    /** @param array<string, array{exists: bool, value: mixed}> $previous */
    private function restoreScope(array $previous): void
    {
        foreach ([self::ORG_KEY, self::SCENE_KEY, self::REQUEST_KEY] as $key) {
            $before = $previous[$key] ?? ['exists' => false, 'value' => null];
            if ($before['exists'] === true) {
                $this->store->set($key, $before['value']);
            } else {
                $this->store->remove($key);
            }
        }
    }
}
