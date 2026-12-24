<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/sand-hello/contract/openapi.yaml
// 源哈希: sha256:0396e77ccbdc2ebbed3dee50fd8b2c4c7eacdb3cd90ed537ea803c2c20fde089
// 生成器: contract-build v1

use Webman\Route;

// 直挂入口不经 Webman plugin 子目录扫描，薄壳在装载回调内自行打开契约路由。
defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
require __DIR__ . '/route.generated.php';

Route::disableDefaultRoute('sandhello');
