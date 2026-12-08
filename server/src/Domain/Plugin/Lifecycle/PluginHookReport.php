<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 一次钩子分发的隔离结果；失败不会中断后续钩子。 */
final readonly class PluginHookReport
{
    /** @param list<PluginHookFailure> $failures */
    public function __construct(public array $failures)
    {
    }

    public function ok(): bool
    {
        return $this->failures === [];
    }

    /** @return list<string> */
    public function messages(): array
    {
        $messages = [];
        foreach ($this->failures as $failure) {
            $messages[] = $failure->hookClass . '：' . $failure->message;
        }

        return $messages;
    }
}
