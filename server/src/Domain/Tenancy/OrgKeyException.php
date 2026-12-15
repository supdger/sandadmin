<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/** 缓存/存储键未通过组织作用域校验。实现 PSR-16 非法键接口，装饰器可按契约上抛。 */
final class OrgKeyException extends \InvalidArgumentException implements \Psr\SimpleCache\InvalidArgumentException
{
}
