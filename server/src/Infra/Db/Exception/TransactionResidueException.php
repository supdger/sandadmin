<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Exception;

/** 请求/任务收尾发现事务仍未结束：连接已尽力回滚，但当前执行单元必须失败。 */
final class TransactionResidueException extends \RuntimeException
{
}
