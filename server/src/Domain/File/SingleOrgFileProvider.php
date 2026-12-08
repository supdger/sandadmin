<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Domain\Tenancy\SingleOrgContext;
use Webman\Http\Request;

/**
 * 单组织部署的可信组织提供方：未显式选择时解析到部署唯一组织；
 * 显式选择其他组织一律拒放，不把非法输入回落成默认组织。
 */
final readonly class SingleOrgFileProvider implements FileOrgProvider
{
    public function orgId(object $request): ?int
    {
        if (!$request instanceof Request) {
            return null;
        }
        $raw = $request->header('x-org-id');
        if (!is_string($raw) || trim($raw) === '') {
            return SingleOrgContext::DEFAULT_ORG_ID;
        }
        $raw = trim($raw);
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $raw) !== 1) {
            return null;
        }

        $orgId = (int) $raw;

        return $orgId === SingleOrgContext::DEFAULT_ORG_ID ? $orgId : null;
    }
}
