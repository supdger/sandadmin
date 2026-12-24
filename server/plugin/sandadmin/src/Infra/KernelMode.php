<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 内核装配模式（P0-16 / D04）：
 * - Local：本地内核模式（server/plugin/sandadmin/）
 * - Vendor：正式发包内核模式（server/vendor/<package>/，仅取得 Packagist 发布授权后启用）
 */
enum KernelMode: string
{
    case Local = 'local';
    case Vendor = 'vendor';
}
