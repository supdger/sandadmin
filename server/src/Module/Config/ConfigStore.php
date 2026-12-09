<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

interface ConfigStore
{
    public function read(ConfigScope $scope, string $key): ?string;

    public function write(ConfigScope $scope, string $key, string $encoded): void;

    public function remove(ConfigScope $scope, string $key): void;

    /** 单调递增的版本号；同一作用域写入与移除都必须推进。 */
    public function revision(ConfigScope $scope): int;
}
