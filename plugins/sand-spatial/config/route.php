<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

// 契约插件路由薄壳；真实路由只由 route.generated.php 注册。

use plugin\sandspatial\app\controller\FloorPlanController;
use Webman\Route;

defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
require __DIR__ . '/route.generated.php';

Route::disableDefaultRoute([FloorPlanController::class, 'show']);
Route::disableDefaultRoute([FloorPlanController::class, 'save']);
Route::disableDefaultRoute([FloorPlanController::class, 'revisions']);
Route::disableDefaultRoute([FloorPlanController::class, 'restore']);
