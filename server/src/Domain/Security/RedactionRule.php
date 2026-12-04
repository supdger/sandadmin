<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

final readonly class RedactionRule
{
    /**
     * @param list<string> $keyFragments 小写蛇形片段；命中字段名即按本规则脱敏
     * @param string|null $valuePattern 可从自由文本识别该值的正则；口令类无安全形状，只能按字段或键值对识别
     */
    public function __construct(
        public SensitiveKind $kind,
        public array $keyFragments,
        public ?string $valuePattern,
    ) {
    }
}
