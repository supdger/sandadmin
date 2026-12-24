<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** 插件已停用或无执行资格时的业务拒绝（HTTP 403 PLUGIN_DISABLED）。 */
final class PluginDisabledException extends DomainException
{
    public function __construct(string $pluginCode, ?\Throwable $previous = null)
    {
        parent::__construct(
            '插件已停用，当前无法访问',
            ErrorCodeRegistry::PLUGIN_DISABLED,
            ['plugin_code' => $pluginCode],
            ErrorCodeRegistry::HTTP_STATUS[ErrorCodeRegistry::PLUGIN_DISABLED],
            $previous,
        );
    }
}
