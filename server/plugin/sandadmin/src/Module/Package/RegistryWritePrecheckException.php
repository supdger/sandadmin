<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 插件账本写入前核验失败；抛出时写入闭包尚未调用。 */
final class RegistryWritePrecheckException extends \RuntimeException
{
}
