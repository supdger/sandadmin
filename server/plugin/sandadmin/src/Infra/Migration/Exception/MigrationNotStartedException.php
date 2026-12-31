<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration\Exception;

/**
 * 迁移在进入意图账本写入前失败：实现方已能证明本次调用没有改变
 * 迁移账本、意图表或业务结构。提交结果不明或意图表已引导后不得使用它。
 */
final class MigrationNotStartedException extends MigrationException implements MigrationZeroWriteProof
{
}
