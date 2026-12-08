<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 数据范围存储内容不完整或不认识。调用方必须 fail-closed。 */
final class DataScopeException extends \RuntimeException
{
}
