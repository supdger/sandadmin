<?php

declare(strict_types=1);

// <contract-generated> 本文件由契约路由表约定生成形状维护，请勿手改路径；
// 源: plugins/sand-spatial/contract/openapi.yaml

use plugin\sandspatial\app\controller\FloorPlanController;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/plugins/sand-spatial/v1/floors/{floorNodeId}/plan', [FloorPlanController::class, 'show']);
Route::put('/api/plugins/sand-spatial/v1/floors/{floorNodeId}/plan', [FloorPlanController::class, 'save']);
Route::get('/api/plugins/sand-spatial/v1/floors/{floorNodeId}/plan/revisions', [FloorPlanController::class, 'revisions']);
Route::post('/api/plugins/sand-spatial/v1/floors/{floorNodeId}/plan/revisions/{revisionId}/restore', [FloorPlanController::class, 'restore']);
