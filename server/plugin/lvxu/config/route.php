<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Webman\Route;

// 首步只复用宿主 SandAI 后台接口；律序不开放隐式默认路由面。
Route::disableDefaultRoute('lvxu');
