<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 节点登记写入失败；uncertain=true 表示提交或回包结果不明，调用方必须熔断本次 token。 */
final class IdNodeWriteException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
