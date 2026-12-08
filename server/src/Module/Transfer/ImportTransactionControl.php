<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/** 大批量导入的事务边界；实现方必须拥有事务所有权并同时覆盖批次写入与幂等认领。 */
interface ImportTransactionControl
{
    public function begin(): void;

    public function commit(): void;

    public function rollBack(): void;
}
