<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Exception\DomainException;

/** 组织上下文护栏拒绝。message 只写调用方能理解的事实，不泄露内部实现。 */
final class OrgContextException extends DomainException
{
    public static function required(?\Throwable $previous = null): self
    {
        return new self('请先选择要操作的组织', ErrorCodeRegistry::ORG_CONTEXT_REQUIRED, [], 400, $previous);
    }

    public static function invalid(?\Throwable $previous = null): self
    {
        return new self('组织标识不正确', ErrorCodeRegistry::ORG_CONTEXT_INVALID, ['org_id' => '组织标识不正确'], 422, $previous);
    }

    public static function disabled(?\Throwable $previous = null): self
    {
        return new self('这个组织已停用', ErrorCodeRegistry::ORG_CONTEXT_DISABLED, [], 403, $previous);
    }

    public static function forbidden(?\Throwable $previous = null): self
    {
        return new self('你没有权限使用这个组织', ErrorCodeRegistry::ORG_CONTEXT_FORBIDDEN, [], 403, $previous);
    }

    public static function unavailable(?\Throwable $previous = null): self
    {
        return new self('组织服务暂时不可用，请稍后再试', ErrorCodeRegistry::ORG_CONTEXT_UNAVAILABLE, [], 503, $previous);
    }
}
