<?php

declare(strict_types=1);

use Sandadmin\Http\PluginHttpEntry;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/sand-probe-dependent/records', PluginHttpEntry::callback('GET', '/api/admin/v1/plugin/sand-probe-dependent/records', 'plugin\\sandprobedependent\\src\\Controller\\ExampleController::index'));
