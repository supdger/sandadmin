<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:97a1578e1a53d63944c96a679b224f40c7686e7b82a0bce73cebd3cd77f0a3e0
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

use Sandadmin\Application\Plugin\PluginHttpInvokerInterface;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Webman\Http\Request;
use Webman\Http\Response;

/** 契约产物静态执行器：只覆盖生成时登记过的插件 HTTP 处理器。 */
final class PluginHttpInvoker implements PluginHttpInvokerInterface
{
    /** @param list<mixed> $routeParams */
    public function invoke(
        string $handlerKey,
        Request $request,
        PluginConnectionIdentity $identity,
        ConnectionRegistry $registry,
        array $routeParams,
    ): Response {
        switch ($handlerKey) {
            default:
                throw new ConnectionAccessException('插件 HTTP 处理器未纳入契约静态执行器');
        }
    }
}
