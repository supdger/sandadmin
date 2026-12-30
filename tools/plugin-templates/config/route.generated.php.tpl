<?php

declare(strict_types=1);

use Sandadmin\Http\PluginHttpEntry;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/{{PLUGIN_CODE}}/records', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/{{PLUGIN_CODE}}/records', '{{NAMESPACE}}\\Controller\\ExampleController::index'));
