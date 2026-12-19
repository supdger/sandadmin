<?php

declare(strict_types=1);

use {{NAMESPACE}}\Controller\ExampleController;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/{{PLUGIN_CODE}}/records', [ExampleController::class, 'index']);
