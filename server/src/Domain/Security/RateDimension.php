<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 独立配额维度。 */
enum RateDimension: string
{
    case Ip = 'ip';
    case Account = 'account';
    case ApiKey = 'api_key';
    case Route = 'route';
    case Organization = 'organization';
}
