<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

enum SensitiveKind: string
{
    case Password = 'password';
    case Token = 'token';
    case Secret = 'secret';
    case Phone = 'phone';
    case IdCard = 'id_card';
    case Email = 'email';
}
