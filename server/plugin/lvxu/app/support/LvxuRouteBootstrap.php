<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace plugin\lvxu\app\support;

use Webman\Bootstrap;
use Workerman\Worker;

/** 在配置装载后、Route::load 前打开契约路由装载标记；config 误读生成表时仍保持空数组。 */
final class LvxuRouteBootstrap implements Bootstrap
{
    /** @param Worker|null $worker */
    public static function start($worker): void
    {
        unset($worker);
        defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
    }
}
