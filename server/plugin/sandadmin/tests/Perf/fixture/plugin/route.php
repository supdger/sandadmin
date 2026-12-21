<?php

declare(strict_types=1);

use Sandadmin\Tests\Perf\BenchAuthMiddleware;
use Sandadmin\Tests\Perf\BenchController;
use Sandadmin\Tests\Perf\BenchErrorMiddleware;
use Webman\Route;

Route::get('/api/dev/bench/empty', [BenchController::class, 'empty']);
Route::get('/api/dev/bench/json', [BenchController::class, 'json']);
Route::get('/api/dev/bench/auth', [BenchController::class, 'auth'])->middleware(BenchAuthMiddleware::class);
Route::post('/api/dev/bench/validate', [BenchController::class, 'validate'])->middleware(BenchErrorMiddleware::class);
Route::post('/api/dev/bench/write', [BenchController::class, 'writeState']);
Route::get('/api/dev/bench/cache-read', [BenchController::class, 'cacheRead']);
Route::get('/api/dev/bench/items/{item_id}', [BenchController::class, 'showItem']);
