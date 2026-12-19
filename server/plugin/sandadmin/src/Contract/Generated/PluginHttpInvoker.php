<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/sand-workflow/contract/openapi.yaml
// 源哈希: sha256:4a74023752f7dc4125a907e403bf833dedbdbc45d850056f5c88a00554cb7d13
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
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::addSign':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->addSign($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::approveTask':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->approveTask($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::createDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->createDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::deleteDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->deleteDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::disableDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->disableDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::disableVersion':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->disableVersion($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::enableDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->enableDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::getDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->getDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::getInstance':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->getInstance($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::getTimeline':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->getTimeline($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::getVersion':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->getVersion($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::listDefinitions':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->listDefinitions($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::listInstances':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->listInstances($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::listTasks':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->listTasks($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::listVersions':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->listVersions($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::publishVersion':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->publishVersion($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::readCopy':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->readCopy($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::rejectTask':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->rejectTask($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::returnTask':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->returnTask($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::startInstance':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->startInstance($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::terminateInstance':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->terminateInstance($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::transferTask':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->transferTask($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::updateDefinition':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->updateDefinition($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::verifyEvent':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->verifyEvent($request, $identity, $registry, ...$routeParams));
            case 'plugin\\sandworkflow\\app\\controller\\ApiController::withdrawInstance':
                return self::response((new \plugin\sandworkflow\app\controller\ApiController())->withdrawInstance($request, $identity, $registry, ...$routeParams));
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
