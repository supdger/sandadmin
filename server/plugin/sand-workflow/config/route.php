<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/sand-workflow/contract/openapi.yaml
// 源哈希: sha256:4a74023752f7dc4125a907e403bf833dedbdbc45d850056f5c88a00554cb7d13
// 生成器: contract-build v1

use Webman\Route;

defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
require __DIR__ . '/route.generated.php';

Route::disableDefaultRoute('sandworkflow');
