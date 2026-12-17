<?php

declare(strict_types=1);

// <contract-generated> 本文件由契约路由表约定生成形状维护，请勿手改路径；
// 源: plugins/sand-workflow/contract/openapi.yaml

use plugin\sandworkflow\app\controller\ApiController;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/sand-workflow/definitions', [ApiController::class, 'listDefinitions']);
Route::post('/api/admin/v1/plugin/sand-workflow/definitions', [ApiController::class, 'createDefinition']);
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', [ApiController::class, 'getDefinition']);
Route::put('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', [ApiController::class, 'updateDefinition']);
Route::delete('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', [ApiController::class, 'deleteDefinition']);
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/enable', [ApiController::class, 'enableDefinition']);
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/disable', [ApiController::class, 'disableDefinition']);
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', [ApiController::class, 'listVersions']);
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', [ApiController::class, 'publishVersion']);
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}', [ApiController::class, 'getVersion']);
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}/disable', [ApiController::class, 'disableVersion']);
Route::get('/api/admin/v1/plugin/sand-workflow/instances', [ApiController::class, 'listInstances']);
Route::post('/api/admin/v1/plugin/sand-workflow/instances', [ApiController::class, 'startInstance']);
Route::get('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}', [ApiController::class, 'getInstance']);
Route::get('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/timeline', [ApiController::class, 'getTimeline']);
Route::post('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/withdrawals', [ApiController::class, 'withdrawInstance']);
Route::post('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/terminations', [ApiController::class, 'terminateInstance']);
Route::get('/api/admin/v1/plugin/sand-workflow/tasks', [ApiController::class, 'listTasks']);
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/approvals', [ApiController::class, 'approveTask']);
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/rejections', [ApiController::class, 'rejectTask']);
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/returns', [ApiController::class, 'returnTask']);
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/transfers', [ApiController::class, 'transferTask']);
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/add-signs', [ApiController::class, 'addSign']);
Route::post('/api/admin/v1/plugin/sand-workflow/copies/{copy_id}/read', [ApiController::class, 'readCopy']);
Route::post('/api/admin/v1/plugin/sand-workflow/events/verify', [ApiController::class, 'verifyEvent']);
