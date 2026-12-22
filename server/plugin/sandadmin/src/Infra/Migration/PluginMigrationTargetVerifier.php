<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/** 插件 SQL 目标对象的执行期归属核验器。 */
interface PluginMigrationTargetVerifier
{
    public function assertTarget(string $objectType, string $objectName, string $context): void;
}
