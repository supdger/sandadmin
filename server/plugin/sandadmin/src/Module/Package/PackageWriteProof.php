<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 网页写申请随请求携带的幂等、来源与操作级二次验证证据。 */
final readonly class PackageWriteProof
{
    public function __construct(
        public string $clientKey,
        public string $clientIp,
        public string $requestHash,
        public ?string $sudoToken,
    ) {
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,63}\z/', $key) === 1;
    }
}
