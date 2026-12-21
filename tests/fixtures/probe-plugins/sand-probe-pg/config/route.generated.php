<?php

declare(strict_types=1);

use plugin\sandprobepg\src\Controller\ExampleController;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/sand-probe-pg/records', [ExampleController::class, 'index']);
