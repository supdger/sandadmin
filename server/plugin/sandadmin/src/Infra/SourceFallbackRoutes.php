<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Sandadmin\Bootstrap\PluginActivation;
use Webman\Route\Route as RouteItem;

/**
 * 顶替 Webman 的兜底路由表：Route::fallback 不经过收集器，执行时又跳过全局中间件，
 * 只有在写入这张表时才能从调用栈认出注册它的插件并挂上启停闸。
 *
 * @extends \ArrayObject<string, RouteItem>
 */
final class SourceFallbackRoutes extends \ArrayObject
{
    /** @param array<string, string> $roots 目录前缀 => 插件目录名 */
    public function __construct(private readonly array $roots)
    {
        parent::__construct();
    }

    #[\Override]
    public function offsetSet(mixed $key, mixed $value): void
    {
        parent::offsetSet($key, PluginActivation::gateFallback((string) $key, $value, $this->roots));
    }
}
