<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 一次请求命中的具体配额桶；scope 用来隔离路由或端点组。 */
final readonly class RateBucket
{
    public function __construct(
        public RateRule $rule,
        public string $subject,
        public string $scope,
    ) {
        if ($this->subject === '' || $this->scope === '') {
            throw new \InvalidArgumentException('限流主体与范围不能为空');
        }
    }

    public function storageKey(): string
    {
        return 'v1|' . $this->rule->dimension->value . '|' . $this->rule->name
            . '|' . hash('sha256', $this->scope . '|' . $this->subject);
    }
}
