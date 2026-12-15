<?php

declare(strict_types=1);

namespace plugin\sandoa\app\controller;

use PDO;
use plugin\sandoa\app\Permission;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\service\OaActor;
use plugin\sandoa\app\service\OaApplication;
use Sandadmin\Http\BizKernel;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * HTTP 薄装配：连接、信封与异常转换；业务规则在 OaApplication 以下。
 * 权限码同时由契约 x-permission 与本类注解声明，宿主构建期统一收集。
 */
final class OaController
{
    #[Permission('物业资产列表', 'sand_oa:asset:index')]
    public function assets(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        return $this->run($request, $identity, $registry, static function (OaApplication $app, OaActor $actor) use ($request): array {
            $query = $request->get();
            return $app->listAssets(is_array($query) ? $query : [], $actor);
        });
    }

    #[Permission('新增物业资产', 'sand_oa:asset:create')]
    public function createAsset(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->createAsset($this->body($request), $actor));
    }

    #[Permission('编辑物业资产', 'sand_oa:asset:update')]
    public function updateAsset(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $asset_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->updateAsset($asset_id, $this->body($request), $actor));
    }

    #[Permission('删除物业资产', 'sand_oa:asset:delete')]
    public function deleteAsset(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $asset_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): object => $app->deleteAsset($asset_id, $actor));
    }

    #[Permission('手动调整租赁状态', 'sand_oa:lease_status:override')]
    public function overrideLeaseStatus(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $asset_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->overrideLeaseStatus($asset_id, $this->body($request), $actor));
    }

    #[Permission('物业资产列表', 'sand_oa:asset:index')]
    public function assetLogs(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $asset_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->assetLogs($asset_id, $actor));
    }

    #[Permission('租赁合同列表', 'sand_oa:contract:index')]
    public function contracts(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        return $this->run($request, $identity, $registry, static function (OaApplication $app, OaActor $actor) use ($request): array {
            $query = $request->get();
            return $app->listContracts(is_array($query) ? $query : [], $actor);
        });
    }

    #[Permission('新增租赁合同', 'sand_oa:contract:create')]
    public function createContract(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->createContract($this->body($request), $actor));
    }

    #[Permission('租赁合同列表', 'sand_oa:contract:index')]
    public function contractDetail(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $contract_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->getContract($contract_id, $actor));
    }

    #[Permission('编辑租赁合同', 'sand_oa:contract:update')]
    public function updateContract(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $contract_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->updateContract($contract_id, $this->body($request), $actor));
    }

    #[Permission('删除租赁合同', 'sand_oa:contract:delete')]
    public function deleteContract(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $contract_id): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): object => $app->deleteContract($contract_id, $actor));
    }

    #[Permission('合同状态流转', 'sand_oa:contract:transition')]
    public function transitionContract(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, string $contract_id, string $action): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->transitionContract($contract_id, $action, $this->body($request), $actor));
    }

    #[Permission('批量查询房间租赁状态', 'sand_oa:room_status:read')]
    public function roomLeaseStatus(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry): Response
    {
        return $this->run($request, $identity, $registry, fn(OaApplication $app, OaActor $actor): array => $app->roomLeaseStatus($this->body($request), $actor));
    }

    /** @param callable(OaApplication,OaActor):mixed $action */
    private function run(Request $request, PluginConnectionIdentity $identity, ConnectionRegistry $registry, callable $action): Response
    {
        try {
            $app = new OaApplication($this->pdo($identity, $registry));
            $actor = $this->actor($request);
            $data = $action($app, $actor);
            $context = (new RequestContextStore())->ensure($request);

            return $this->json(200, [
                'code' => 'OK',
                'message' => 'ok',
                'data' => $data,
                'request_id' => $context->requestId,
            ]);
        } catch (OaException $error) {
            $context = (new RequestContextStore())->ensure($request);

            return $this->json($error->httpStatus, [
                'code' => $error->errorCode,
                'message' => $error->getMessage(),
                'fields' => (object) $error->fields,
                'request_id' => $context->requestId,
            ]);
        }
    }

    private function pdo(PluginConnectionIdentity $identity, ConnectionRegistry $registry): PDO
    {
        // sand_oa 是插件在契约 x-connections 中声明的命名连接；DBAL 与 PDO 接缝
        // 在宿主 ProcessDatabase 内共享同一原生连接，因此桥接写入和业务写入同事务。
        try {
            $connection = $registry->forPlugin($identity, 'sand_oa');
        } catch (ConnectionAccessException $error) {
            if (!str_contains($error->getMessage(), '未登记')) {
                throw $error;
            }
            // 单租户演示包允许回落宿主默认库；正式安装通道 provisioning 出 sand_oa 后自动走命名连接。
            $connection = $registry->host();
        }
        $native = $connection->getNativeConnection();
        if (!$native instanceof PDO) {
            throw new \RuntimeException('sand-oa 需要 PDO 原生连接');
        }

        return $native;
    }

    private function actor(Request $request): OaActor
    {
        (new RequestContextStore())->ensure($request);
        $kernel = BizKernel::fromWebman();
        $principal = $kernel?->principal->resolve($request);
        if ($principal === null) {
            throw OaException::permissionDenied();
        }

        return new OaActor((string) $principal->userId, $principal->name, $principal->permissions, $principal->isSuper);
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        $body = $request->post();
        if (!is_array($body)) {
            return [];
        }
        $result = [];
        foreach ($body as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = '{"code":"INTERNAL_ERROR","message":"系统出了点问题，请稍后再试"}';
            $status = 500;
        }

        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], $encoded);
    }
}
