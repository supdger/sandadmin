<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 插件账本条件更新未命中：这类异常只表示本次写入没有发生，
 * 调用方不得把它当成「自己已写过但结果不明」去回滚别人的升级状态。
 */
final class PluginRegistryConflictException extends \RuntimeException
{
}
