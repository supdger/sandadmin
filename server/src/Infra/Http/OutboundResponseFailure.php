<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Http;

use Sandadmin\Domain\Http\OutboundResponse;

/** 熔断记账内部信号：5xx 已拿到响应，计失败后仍把原响应还给调用方。 */
final class OutboundResponseFailure extends \RuntimeException
{
    public function __construct(public readonly OutboundResponse $response)
    {
        parent::__construct('下游返回失败状态');
    }
}
