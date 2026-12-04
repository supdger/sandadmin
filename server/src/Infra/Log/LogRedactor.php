<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Log;

use Sandadmin\Domain\Security\Redactor;

/** Monolog processor 适配器；__invoke 是 Monolog 处理器契约入口。 */
final class LogRedactor
{
    private readonly Redactor $redactor;

    public function __construct(?Redactor $redactor = null)
    {
        $this->redactor = $redactor ?? Redactor::standard();
    }

    /**
     * @param array<array-key, mixed> $record Monolog 2 的 record 形状
     * @return array<array-key, mixed>
     */
    public function __invoke(array $record): array
    {
        if (isset($record['message']) && is_string($record['message'])) {
            $record['message'] = $this->redactor->redactText($record['message']);
        }
        if (isset($record['context']) && is_array($record['context'])) {
            $record['context'] = $this->redactor->redactContext($record['context']);
        }
        if (isset($record['extra']) && is_array($record['extra'])) {
            $record['extra'] = $this->redactor->redactContext($record['extra']);
        }

        return $record;
    }
}
