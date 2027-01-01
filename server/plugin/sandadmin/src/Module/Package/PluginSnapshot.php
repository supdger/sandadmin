<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 生命周期动作开始前的账本行快照；动作失败时按它逐项写回，不重新推断启停。 */
final readonly class PluginSnapshot
{
    public function __construct(
        public string $name,
        public string $version,
        public string $manifestSha256,
        public string $state,
        public string $desiredState,
        public ?string $uninstallTime = null,
        public ?int $stateVersion = null,
        public ?string $resumeState = null,
    ) {
    }
}
