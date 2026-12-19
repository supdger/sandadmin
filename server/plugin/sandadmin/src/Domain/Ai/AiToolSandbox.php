<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * AI 工具调用安全闸门：白名单 → 通道策略（Agent 工具白名单与读写分级上限）→ 组织归属 → 操作人权限
 * → Schema → 高危确认 → 执行 → 输出校验与脱敏。
 * 模型传来的工具名和参数永远只是不可信输入；本类不读全局身份、不放行未登记工具。
 */
final readonly class AiToolSandbox
{
    public function __construct(
        private AiToolRegistry $registry,
        private AiPermissionProbe $permissions,
        private AiRedactor $redactor,
        private ?AiConfirmationIssuer $confirmations,
        private AiToolAudit $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function invoke(
        AiToolContext $context,
        string $tool,
        array $arguments,
        ?string $confirmationToken = null,
        ?AiToolPolicy $policy = null,
    ): AiToolOutcome {
        $started = microtime(true);
        $spec = $this->registry->get($tool);
        if (!$spec instanceof AiToolSpec) {
            return $this->finish($context, $tool, AiToolTier::Read, AiToolOutcome::reject($tool, $this->redacted($arguments), 'AI_TOOL_UNKNOWN'), $arguments, $started);
        }
        $extra = $spec->redactFields;
        if ($policy !== null && !$policy->allowsTool($tool)) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_TOOL_NOT_ALLOWED'), $arguments, $started, $extra);
        }
        if ($policy !== null && !$policy->maxTier->allows($spec->tier)) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_TOOL_TIER_FORBIDDEN'), $arguments, $started, $extra);
        }
        if (!$spec->allowsOrg($context->orgId) || !$this->permissions->inOrg($context->orgId, $context->actorId)) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_ORG_FORBIDDEN'), $arguments, $started, $extra);
        }
        if (!$this->permissions->hasPermission($context->orgId, $context->actorId, $spec->permission)) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_TOOL_FORBIDDEN'), $arguments, $started, $extra);
        }
        if (AiSchemaValidator::validate($spec->inputSchema, $arguments) !== []) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_TOOL_SCHEMA'), $arguments, $started, $extra);
        }
        if ($spec->tier === AiToolTier::HighRisk) {
            if ($this->confirmations === null || $confirmationToken === null) {
                return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_CONFIRMATION_REQUIRED'), $arguments, $started, $extra);
            }
            if (!$this->confirmations->consume($context, $tool, $arguments, $confirmationToken)) {
                return $this->finish($context, $tool, $spec->tier, AiToolOutcome::reject($tool, $this->redacted($arguments, $extra), 'AI_CONFIRMATION_INVALID'), $arguments, $started, $extra);
            }
        }

        try {
            $output = $spec->handler->handle($context, $arguments);
        } catch (\Throwable) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::fail($tool, $this->redacted($arguments, $extra), 'AI_TOOL_EXECUTION'), $arguments, $started, $extra);
        }
        if ($spec->outputSchema !== null && AiSchemaValidator::validate($spec->outputSchema, $output) !== []) {
            return $this->finish($context, $tool, $spec->tier, AiToolOutcome::fail($tool, $this->redacted($arguments, $extra), 'AI_TOOL_OUTPUT'), $arguments, $started, $extra);
        }

        return $this->finish($context, $tool, $spec->tier, AiToolOutcome::ok($tool, $this->redacted($arguments, $extra), $this->redacted($output, $extra)), $arguments, $started, $extra);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string> $extra
     */
    private function finish(
        AiToolContext $context,
        string $tool,
        AiToolTier $tier,
        AiToolOutcome $outcome,
        array $arguments,
        float $started,
        array $extra = [],
    ): AiToolOutcome {
        $outputDigest = $outcome->output === [] ? hash('sha256', '{}') : $this->safeDigest($outcome->output);
        $this->audit->record(new AiToolEvent(
            $context->orgId,
            $context->actorId,
            $context->requestId,
            $tool,
            $tier,
            $outcome->state,
            $outcome->errorCode,
            $this->safeDigest($this->redacted($arguments, $extra)),
            $outputDigest,
            (int) round((microtime(true) - $started) * 1000),
        ));

        return $outcome;
    }

    /**
     * @param array<string, mixed> $value
     * @param list<string> $extra
     *
     * @return array<string, mixed>
     */
    private function redacted(array $value, array $extra = []): array
    {
        return $this->redactor->redactArray($value, $extra);
    }

    /** @param array<string, mixed> $arguments */
    private function safeDigest(array $arguments): string
    {
        try {
            return AiDigest::ofArguments($arguments);
        } catch (\InvalidArgumentException) {
            return hash('sha256', 'invalid-ai-arguments');
        }
    }
}
