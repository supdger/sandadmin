<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileOrgProvider;
use Sandadmin\Http\OrgContextStore;
use Webman\Http\Request;

/** 文件组织提供方：只采用组织中间件或签名下载控制器显式绑定的可信上下文。 */
final readonly class OrgContextFileProvider implements FileOrgProvider
{
    public function orgId(object $request): ?int
    {
        if (!$request instanceof Request) {
            return null;
        }
        $context = (new OrgContextStore())->get();
        if ($context === null) {
            return null;
        }

        return $context->org()->orgId();
    }
}
