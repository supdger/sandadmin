<?php

declare(strict_types=1);

use Sandadmin\Http\PluginHttpEntry;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/plugins/sand-oa/v1/assets', PluginHttpEntry::callback('GET', '/api/plugins/sand-oa/v1/assets', 'plugin\\sandoa\\app\\controller\\OaController::assets'));
Route::post('/api/plugins/sand-oa/v1/assets', PluginHttpEntry::callback('POST', '/api/plugins/sand-oa/v1/assets', 'plugin\\sandoa\\app\\controller\\OaController::createAsset'));
Route::put('/api/plugins/sand-oa/v1/assets/{asset_id}', PluginHttpEntry::callback('PUT', '/api/plugins/sand-oa/v1/assets/{asset_id}', 'plugin\\sandoa\\app\\controller\\OaController::updateAsset'));
Route::delete('/api/plugins/sand-oa/v1/assets/{asset_id}', PluginHttpEntry::callback('DELETE', '/api/plugins/sand-oa/v1/assets/{asset_id}', 'plugin\\sandoa\\app\\controller\\OaController::deleteAsset'));
Route::post('/api/plugins/sand-oa/v1/assets/{asset_id}/lease-status', PluginHttpEntry::callback('POST', '/api/plugins/sand-oa/v1/assets/{asset_id}/lease-status', 'plugin\\sandoa\\app\\controller\\OaController::overrideLeaseStatus'));
Route::get('/api/plugins/sand-oa/v1/assets/{asset_id}/lease-status-logs', PluginHttpEntry::callback('GET', '/api/plugins/sand-oa/v1/assets/{asset_id}/lease-status-logs', 'plugin\\sandoa\\app\\controller\\OaController::assetLogs'));
Route::get('/api/plugins/sand-oa/v1/contracts', PluginHttpEntry::callback('GET', '/api/plugins/sand-oa/v1/contracts', 'plugin\\sandoa\\app\\controller\\OaController::contracts'));
Route::post('/api/plugins/sand-oa/v1/contracts', PluginHttpEntry::callback('POST', '/api/plugins/sand-oa/v1/contracts', 'plugin\\sandoa\\app\\controller\\OaController::createContract'));
Route::get('/api/plugins/sand-oa/v1/contracts/{contract_id}', PluginHttpEntry::callback('GET', '/api/plugins/sand-oa/v1/contracts/{contract_id}', 'plugin\\sandoa\\app\\controller\\OaController::contractDetail'));
Route::put('/api/plugins/sand-oa/v1/contracts/{contract_id}', PluginHttpEntry::callback('PUT', '/api/plugins/sand-oa/v1/contracts/{contract_id}', 'plugin\\sandoa\\app\\controller\\OaController::updateContract'));
Route::delete('/api/plugins/sand-oa/v1/contracts/{contract_id}', PluginHttpEntry::callback('DELETE', '/api/plugins/sand-oa/v1/contracts/{contract_id}', 'plugin\\sandoa\\app\\controller\\OaController::deleteContract'));
Route::post('/api/plugins/sand-oa/v1/contracts/{contract_id}/transitions/{action}', PluginHttpEntry::callback('POST', '/api/plugins/sand-oa/v1/contracts/{contract_id}/transitions/{action}', 'plugin\\sandoa\\app\\controller\\OaController::transitionContract'));
Route::post('/api/plugins/sand-oa/v1/room-lease-status', PluginHttpEntry::callback('POST', '/api/plugins/sand-oa/v1/room-lease-status', 'plugin\\sandoa\\app\\controller\\OaController::roomLeaseStatus'));
