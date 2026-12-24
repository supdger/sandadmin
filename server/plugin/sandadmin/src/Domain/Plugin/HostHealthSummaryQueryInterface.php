<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控健康摘要查询接口（controlled_service），替代插件直查迁移账本与宿主连接。 */
interface HostHealthSummaryQueryInterface
{
    /**
     * @return array{
     *     status: string,
     *     php_version: string,
     *     database_driver: string,
     *     database_ok: bool,
     *     database_error: string,
     *     release_version: string,
     *     migration_count: int,
     *     server_time: string
     * }
     */
    public function summary(): array;
}
