<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration\Exception;

/**
 * 迁移调用方能证明本次调用没有改变迁移账本、意图表或业务结构。
 */
interface MigrationZeroWriteProof
{
}
