<?php

declare(strict_types=1);

use plugin\sandprobedependent\src\Controller\ExampleController;
use Webman\Route;

if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {
    return [];
}

Route::get('/api/admin/v1/plugin/sand-probe-dependent/records', [ExampleController::class, 'index']);
