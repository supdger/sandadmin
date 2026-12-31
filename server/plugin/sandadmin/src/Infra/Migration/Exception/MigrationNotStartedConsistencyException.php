<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration\Exception;

/**
 * 写入前的迁移一致性拒绝；保留一致性类型供 CLI 与调用方分类。
 */
final class MigrationNotStartedConsistencyException extends MigrationConsistencyException implements MigrationZeroWriteProof
{
}
