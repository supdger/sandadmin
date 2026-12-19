<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/lvxu/contract/openapi.yaml
// 源哈希: sha256:a007125837b31e3071e5bfb287733f5ec500009c6fdaa245f81ec5e4f18316ef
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

Route::get('/api/admin/v1/plugin/lvxu/cases', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/lvxu/cases', 'plugin\\lvxu\\app\\controller\\CaseController::index'));
Route::post('/api/admin/v1/plugin/lvxu/cases', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/lvxu/cases', 'plugin\\lvxu\\app\\controller\\CaseController::store'));
Route::get('/api/admin/v1/plugin/lvxu/cases/{case_id}', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/lvxu/cases/{case_id}', 'plugin\\lvxu\\app\\controller\\CaseController::show'));
Route::put('/api/admin/v1/plugin/lvxu/cases/{case_id}', PluginHttpEntry::callback('PUT', '/api/admin/v1/plugin/lvxu/cases/{case_id}', 'plugin\\lvxu\\app\\controller\\CaseController::update'));
Route::post('/api/admin/v1/plugin/lvxu/cases/{case_id}/archive', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/lvxu/cases/{case_id}/archive', 'plugin\\lvxu\\app\\controller\\CaseController::archive'));
Route::post('/api/admin/v1/plugin/lvxu/knowledge/documents', PluginHttpEntry::callback('POST', '/api/admin/v1/plugin/lvxu/knowledge/documents', 'plugin\\lvxu\\app\\controller\\KnowledgeController::store'));
Route::get('/api/admin/v1/plugin/lvxu/knowledge/documents', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/lvxu/knowledge/documents', 'plugin\\lvxu\\app\\controller\\KnowledgeController::search'));
