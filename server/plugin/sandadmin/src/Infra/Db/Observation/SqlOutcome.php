<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

/** SQL 执行结果口径：事件不携带原始异常文本，避免把凭据或绑定值写进日志。 */
enum SqlOutcome: string
{
    case Success = 'success';
    case Error = 'error';
}
