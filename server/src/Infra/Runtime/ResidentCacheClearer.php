<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

/** 常驻进程内可清理缓存的契约；实现只允许清缓存，不许清连接或配置。 */
interface ResidentCacheClearer
{
    public function clearResidentCache(): void;
}
