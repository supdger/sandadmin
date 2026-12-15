<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

final readonly class ScheduleEntry
{
    public function __construct(
        public string $code,
        public ?string $pluginCode,
        public bool $enabled,
        public ScheduleSpec $spec,
        public ?\DateTimeImmutable $nextRunTime,
    ) {
        if ($this->code === '' || strlen($this->code) > 128) {
            throw new InvalidScheduleException('调度编码不正确');
        }
    }
}
