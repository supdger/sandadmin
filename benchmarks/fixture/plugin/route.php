<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Sandadmin\Benchmarks\RealBenchController;
use Webman\Route;

require_once dirname(__DIR__) . '/RealBenchController.php';

Route::get('/api/dev/real-bench/items/{item_id}', [RealBenchController::class, 'readItem']);
Route::get('/api/dev/real-bench/authz', [RealBenchController::class, 'checkAuthz']);
Route::post('/api/dev/real-bench/id-batch', [RealBenchController::class, 'writeBatch']);
Route::get('/api/dev/real-bench/org-items', [RealBenchController::class, 'listOrgItems']);
Route::post('/api/dev/real-bench/outbox-consume', [RealBenchController::class, 'consumeOutbox']);
Route::get('/api/dev/real-bench/cache-read', [RealBenchController::class, 'readCache']);
