<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 强脱敏管道：记录器在事件入队前必须顺序执行全部阶段，不允许调用方跳过。 */
final readonly class AuditRedactionPipeline
{
    /** @var list<AuditRedactionStage> */
    private array $stages;

    /** @param array<array-key, mixed> $stages */
    public function __construct(array $stages)
    {
        $normalized = [];
        foreach ($stages as $stage) {
            if (!$stage instanceof AuditRedactionStage) {
                throw new \InvalidArgumentException('审计脱敏阶段类型非法');
            }
            $normalized[] = $stage;
        }
        if ($normalized === []) {
            throw new \InvalidArgumentException('审计脱敏管道不能为空');
        }
        $this->stages = $normalized;
    }

    public static function strict(): self
    {
        return new self([
            new SensitiveKeyRedactor(),
            new SensitiveValueRedactor(),
        ]);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public function redactArray(array $payload): array
    {
        $redacted = $payload;
        foreach ($this->stages as $stage) {
            $redacted = $stage->redactArray($redacted);
        }

        return $redacted;
    }

    public function redactText(string $text): string
    {
        $redacted = $text;
        foreach ($this->stages as $stage) {
            $redacted = $stage->redactText($redacted);
        }

        return $redacted;
    }
}
