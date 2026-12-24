<?php

declare(strict_types=1);

use Webman\Route;

// 直挂入口不经 Webman plugin 子目录扫描，薄壳在装载回调内自行打开契约路由。
defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
require __DIR__ . '/route.generated.php';

Route::disableDefaultRoute('{{NAMESPACE_STEM}}');
