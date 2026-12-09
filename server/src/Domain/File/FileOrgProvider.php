<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * 文件请求组织解析接缝。实现方只能返回已经完成可信度判定的组织号；
 * 请求头原文、缺失组织或越权组织都不能静默落到默认组织。
 */
interface FileOrgProvider
{
    /** @param object $request webman 请求对象；实现方自行收窄类型 */
    public function orgId(object $request): ?int;
}
