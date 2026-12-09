<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Domain\Runtime\ContextStoreInterface;
use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\RequestContextInterface;
use Sandadmin\Infra\Runtime\ScopedContextStore;

/**
 * 组织请求上下文的唯一取放口。实例本身不保存请求态，实际存储落在
 * ContextStoreInterface 的请求作用域；中间件收尾必须 clear。
 */
final class OrgContextStore
{
    private const KEY = 'org_request_context';

    public function __construct(private readonly ContextStoreInterface $store = new ScopedContextStore())
    {
    }

    public function set(RequestContextInterface $context): void
    {
        $this->store->set(self::KEY, $context);
    }

    public function get(): ?RequestContextInterface
    {
        $value = $this->store->get(self::KEY);

        return $value instanceof RequestContextInterface ? $value : null;
    }

    public function has(): bool
    {
        return $this->get() !== null;
    }

    /** 业务面取当前组织只能走这个 fail-closed 入口；缺失或已清理一律拒放。 */
    public function requireCurrent(): RequestContextInterface
    {
        $context = $this->get();
        if (!$context instanceof RequestContextInterface) {
            throw OrgContextException::required();
        }
        try {
            $context->org();
        } catch (\LogicException $error) {
            throw OrgContextException::required($error);
        }

        return $context;
    }

    public function clear(): void
    {
        $this->store->remove(self::KEY);
    }
}
