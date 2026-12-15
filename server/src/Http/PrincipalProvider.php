<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Module\Org\OrgActor;

/**
 * 请求操作人解析。生产由 SessionPrincipal 按会话实时解析，
 * 开发构建可由本机登录身份实现替换。
 */
interface PrincipalProvider
{
    public function resolve(object $request): ?OrgActor;
}
