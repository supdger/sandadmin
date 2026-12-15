<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/**
 * 一次放行产生的唯一许可。generation 标识熔断代次，expiresAtMs 是绝对毫秒
 * 截止；complete 只能由同代、未过期且未核销的许可完成，迟到与跨代结果忽略。
 */
final readonly class CircuitPermit
{
    public function __construct(
        public string $id,
        public int $generation,
        public int $expiresAtMs,
        public bool $probe,
    ) {
        if ($this->id === '') {
            throw new \InvalidArgumentException('熔断许可不能为空');
        }
        if ($this->generation < 0 || $this->expiresAtMs < 0) {
            throw new \InvalidArgumentException('熔断许可代次或时限不正确');
        }
    }
}
