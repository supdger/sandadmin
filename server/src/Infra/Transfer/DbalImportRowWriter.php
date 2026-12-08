<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Transfer;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Transfer\ImportField;

/**
 * 单行导入落库契约。实现方只能用传入连接写本组织的业务表，
 * 事务边界由 DbalImportBatchWriter 与导入引擎统一控制。
 *
 * @phpstan-import-type ImportValue from ImportField
 */
interface DbalImportRowWriter
{
    /** @param array<string, ImportValue> $row */
    public function write(Connection $connection, array $row, string $orgKey, string $kind): void;
}
