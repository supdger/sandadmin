<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/** 单从副本端点；多从选择策略后续只替换 ReplicaSelector。 */
final readonly class ReplicaEndpoint
{
    public function __construct(
        public string $logicalName,
        public string $targetDigest,
    ) {
    }
}
