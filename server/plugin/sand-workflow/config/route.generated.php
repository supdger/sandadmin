<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/sand-workflow/contract/openapi.yaml
// 源哈希: sha256:4a74023752f7dc4125a907e403bf833dedbdbc45d850056f5c88a00554cb7d13
// 生成器: contract-build v1

use Sandadmin\Http\PluginHttpEntry;
use Webman\Route;

// Config::loadFromDir 会按 *.php 误包本表（只排除基名 route.php）：
// 那时无 FastRoute collector，直接注册会致命。装载标记只由
// config/route.php 在 Route::load 回调内定义，缺席即返回空数组、
// 无害并入配置树。
if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/sand-workflow/definitions', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/definitions', 'plugin\\sandworkflow\\app\\controller\\ApiController::listDefinitions'));
Route::post('/api/admin/v1/plugin/sand-workflow/definitions', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/definitions', 'plugin\\sandworkflow\\app\\controller\\ApiController::createDefinition'));
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', 'plugin\\sandworkflow\\app\\controller\\ApiController::getDefinition'));
Route::put('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', PluginHttpEntry::callback('PUT', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', 'plugin\\sandworkflow\\app\\controller\\ApiController::updateDefinition'));
Route::delete('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', PluginHttpEntry::callback('DELETE', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}', 'plugin\\sandworkflow\\app\\controller\\ApiController::deleteDefinition'));
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/enable', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/enable', 'plugin\\sandworkflow\\app\\controller\\ApiController::enableDefinition'));
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/disable', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/disable', 'plugin\\sandworkflow\\app\\controller\\ApiController::disableDefinition'));
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', 'plugin\\sandworkflow\\app\\controller\\ApiController::listVersions'));
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions', 'plugin\\sandworkflow\\app\\controller\\ApiController::publishVersion'));
Route::get('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}', 'plugin\\sandworkflow\\app\\controller\\ApiController::getVersion'));
Route::post('/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}/disable', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/definitions/{definition_id}/versions/{version_id}/disable', 'plugin\\sandworkflow\\app\\controller\\ApiController::disableVersion'));
Route::get('/api/admin/v1/plugin/sand-workflow/instances', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/instances', 'plugin\\sandworkflow\\app\\controller\\ApiController::listInstances'));
Route::post('/api/admin/v1/plugin/sand-workflow/instances', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/instances', 'plugin\\sandworkflow\\app\\controller\\ApiController::startInstance'));
Route::get('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/instances/{instance_id}', 'plugin\\sandworkflow\\app\\controller\\ApiController::getInstance'));
Route::get('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/timeline', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/timeline', 'plugin\\sandworkflow\\app\\controller\\ApiController::getTimeline'));
Route::post('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/withdrawals', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/withdrawals', 'plugin\\sandworkflow\\app\\controller\\ApiController::withdrawInstance'));
Route::post('/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/terminations', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/instances/{instance_id}/terminations', 'plugin\\sandworkflow\\app\\controller\\ApiController::terminateInstance'));
Route::get('/api/admin/v1/plugin/sand-workflow/tasks', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-workflow/tasks', 'plugin\\sandworkflow\\app\\controller\\ApiController::listTasks'));
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/approvals', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/approvals', 'plugin\\sandworkflow\\app\\controller\\ApiController::approveTask'));
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/rejections', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/rejections', 'plugin\\sandworkflow\\app\\controller\\ApiController::rejectTask'));
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/returns', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/returns', 'plugin\\sandworkflow\\app\\controller\\ApiController::returnTask'));
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/transfers', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/transfers', 'plugin\\sandworkflow\\app\\controller\\ApiController::transferTask'));
Route::post('/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/add-signs', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/tasks/{task_id}/add-signs', 'plugin\\sandworkflow\\app\\controller\\ApiController::addSign'));
Route::post('/api/admin/v1/plugin/sand-workflow/copies/{copy_id}/read', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/copies/{copy_id}/read', 'plugin\\sandworkflow\\app\\controller\\ApiController::readCopy'));
Route::post('/api/admin/v1/plugin/sand-workflow/events/verify', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/sand-workflow/events/verify', 'plugin\\sandworkflow\\app\\controller\\ApiController::verifyEvent'));
