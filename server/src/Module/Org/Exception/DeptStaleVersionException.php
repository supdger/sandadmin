<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org\Exception;

/** 删除/编辑时部门版本已被并发写推进。 */
final class DeptStaleVersionException extends \RuntimeException
{
}
