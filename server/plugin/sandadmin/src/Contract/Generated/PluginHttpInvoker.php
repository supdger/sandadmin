<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/lvxu/contract/openapi.yaml
// 源哈希: sha256:a007125837b31e3071e5bfb287733f5ec500009c6fdaa245f81ec5e4f18316ef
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
            case 'plugin\\lvxu\\app\\controller\\CaseController::archive':
                return self::response((new \plugin\lvxu\app\controller\CaseController())->archive($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\CaseController::index':
                return self::response((new \plugin\lvxu\app\controller\CaseController())->index($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\CaseController::show':
                return self::response((new \plugin\lvxu\app\controller\CaseController())->show($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\CaseController::store':
                return self::response((new \plugin\lvxu\app\controller\CaseController())->store($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\CaseController::update':
                return self::response((new \plugin\lvxu\app\controller\CaseController())->update($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\KnowledgeController::search':
                return self::response((new \plugin\lvxu\app\controller\KnowledgeController())->search($request, $identity, $registry, ...$routeParams));
            case 'plugin\\lvxu\\app\\controller\\KnowledgeController::store':
                return self::response((new \plugin\lvxu\app\controller\KnowledgeController())->store($request, $identity, $registry, ...$routeParams));
            default:
                throw new ConnectionAccessException('插件 HTTP 处理器未纳入契约静态执行器');
        }
    }

    private static function response(mixed $response): Response
    {
        if (!$response instanceof Response) {
            throw new \RuntimeException('插件 HTTP 处理器必须返回 Response');
        }

        return $response;
    }
}
