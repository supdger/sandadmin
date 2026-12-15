<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

use PDO;
use plugin\sandoa\app\domain\LeaseStatusCalculator;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\repository\OaRepository;
use plugin\sandoa\app\spatial\SpatialUsageBridge;
use plugin\sandoa\app\contract\SpatialUsageBridgeInterface;
use plugin\sandoa\app\support\SnowflakeIdGenerator;

/** 应用装配与权限入口：HTTP 层只做形状转换，业务规则全部在这里以下。 */
final class OaApplication
{
    public readonly AssetService $assets;
    public readonly ContractService $contracts;
    public readonly LeaseStatusService $leaseStatuses;

    public function __construct(PDO $pdo, ?SpatialUsageBridgeInterface $bridge = null, ?SnowflakeIdGenerator $ids = null)
    {
        $repository = new OaRepository($pdo);
        $ids ??= new SnowflakeIdGenerator(1);
        $bridge ??= new SpatialUsageBridge();
        $this->assets = new AssetService($repository, $ids, $bridge);
        $this->contracts = new ContractService($repository, $ids, $bridge);
        $this->leaseStatuses = new LeaseStatusService($repository, $ids, new LeaseStatusCalculator(), $bridge);
    }

    /** @param array<string, mixed> $query */
    public function listAssets(array $query, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:asset:index');
        $this->closeExpired();
        $page = $this->assets->search($query);
        $page['items'] = array_map(fn(array $row): array => $this->assetApi($row), $page['items']);

        return $page;
    }

    /** @param array<string, mixed> $body */
    public function createAsset(array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:asset:create');
        $this->closeExpired();

        return $this->assetApi($this->assets->create($body, $actor));
    }

    /** @param array<string, mixed> $body */
    public function updateAsset(string $id, array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:asset:update');
        $this->closeExpired();

        return $this->assetApi($this->assets->update($this->id($id), $body, $actor));
    }

    public function deleteAsset(string $id, OaActor $actor): object
    {
        $this->require($actor, 'sand_oa:asset:delete');
        $this->closeExpired();
        $this->assets->delete($this->id($id), $actor);

        return new \stdClass();
    }

    /** @param array<string, mixed> $body */
    public function overrideLeaseStatus(string $id, array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:lease_status:override');
        $this->closeExpired();
        $status = $body['lease_status'] ?? null;
        if ($status === '') {
            $status = null;
        }
        if ($status !== null && !is_string($status)) {
            throw OaException::invalid(['lease_status' => ['租赁状态不正确']]);
        }

        return $this->leaseStatuses->override($this->id($id), $status, (string) ($body['reason'] ?? ''), $actor);
    }

    /** @return array<string, mixed> */
    public function assetLogs(string $id, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:asset:index');
        $this->closeExpired();
        $logs = array_map(fn(array $row): array => $this->logApi($row), $this->leaseStatuses->logs($this->id($id)));

        return ['items' => $logs];
    }

    /** @param array<string, mixed> $query */
    public function listContracts(array $query, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:contract:index');
        $this->closeExpired();
        $page = $this->contracts->search($query);
        $page['items'] = array_map(fn(array $row): array => $this->contractApi($row), $page['items']);

        return $page;
    }

    public function getContract(string $id, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:contract:index');
        $this->closeExpired();

        return $this->contractApi($this->contracts->detail($this->id($id)));
    }

    /** @param array<string, mixed> $body */
    public function createContract(array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:contract:create');
        $this->closeExpired();

        return $this->contractApi($this->contracts->create($body, $actor));
    }

    /** @param array<string, mixed> $body */
    public function updateContract(string $id, array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:contract:update');
        $this->closeExpired();

        return $this->contractApi($this->contracts->update($this->id($id), $body, $actor));
    }

    public function deleteContract(string $id, OaActor $actor): object
    {
        $this->require($actor, 'sand_oa:contract:delete');
        $this->closeExpired();
        $this->contracts->delete($this->id($id), $actor);

        return new \stdClass();
    }

    public function transitionContract(string $id, string $action, array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:contract:transition');
        if ($action !== 'renew') {
            $this->closeExpired();
        }
        $contractId = $this->id($id);
        $result = match ($action) {
            'activate' => $this->contracts->activate($contractId, $actor),
            'renew' => $this->contracts->renew($contractId, $body, $actor),
            'early-terminate' => $this->contracts->earlyTerminate(
                $contractId,
                is_array($body['asset_ids'] ?? null) ? $body['asset_ids'] : [],
                (string) ($body['reason'] ?? ''),
                $actor,
            ),
            'terminate' => $this->contracts->terminate($contractId, (string) ($body['reason'] ?? ''), $actor),
            default => throw OaException::invalid(['action' => ['合同操作不正确']]),
        };

        return $this->contractApi($result);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    public function roomLeaseStatus(array $body, OaActor $actor): array
    {
        $this->require($actor, 'sand_oa:room_status:read');
        $this->closeExpired();
        $raw = $body['spatial_node_ids'] ?? [];
        if (!is_array($raw)) {
            throw OaException::invalid(['spatial_node_ids' => ['请传入空间节点 ID 数组']]);
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $ids[] = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $ids[] = (int) $value;
            }
        }
        if ($ids === []) {
            throw OaException::invalid(['spatial_node_ids' => ['请至少传入一个空间节点 ID']]);
        }

        return ['items' => $this->leaseStatuses->batchBySpatialNodes($ids)];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function assetApi(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['spatial_node_id'] = isset($row['spatial_node_id']) && $row['spatial_node_id'] !== null ? (string) $row['spatial_node_id'] : null;
        unset($row['binding_key']);
        $row['is_self_use'] = $row['is_self_use'] === true || $row['is_self_use'] === 1 || $row['is_self_use'] === '1';
        if (isset($row['area']) && $row['area'] !== null) {
            $row['area'] = (string) $row['area'];
        }
        $status = $this->leaseStatuses->assetStatusPayload($row);
        $row['lease_status'] = $status['lease_status'];
        $row['automatic_status'] = $status['automatic_status'];
        $row['color_semantic'] = $status['color_semantic'];

        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function contractApi(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['parent_contract_id'] = isset($row['parent_contract_id']) && $row['parent_contract_id'] !== null ? (string) $row['parent_contract_id'] : null;
        $row['rent_amount'] = (string) $row['rent_amount'];
        $row['deposit_amount'] = (string) $row['deposit_amount'];
        if (isset($row['assets']) && is_array($row['assets'])) {
            $row['assets'] = array_map(function (array $item): array {
                foreach (['id', 'contract_id', 'asset_id', 'spatial_node_id'] as $key) {
                    if (isset($item[$key])) {
                        $item[$key] = (string) $item[$key];
                    }
                }

                return $item;
            }, $row['assets']);
        }

        return $row;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function logApi(array $row): array
    {
        foreach (['id', 'asset_id', 'contract_id'] as $key) {
            if (isset($row[$key]) && $row[$key] !== null) {
                $row[$key] = (string) $row[$key];
            }
        }

        return $row;
    }

    private function id(string $raw): int
    {
        if (preg_match('/^\d{1,19}$/', $raw) !== 1) {
            throw OaException::invalid(['id' => ['ID 不正确']]);
        }

        return (int) $raw;
    }

    private function closeExpired(): void
    {
        $this->leaseStatuses->closeExpired();
    }

    private function require(OaActor $actor, string $permission): void
    {
        if (!$actor->can($permission)) {
            throw OaException::permissionDenied();
        }
    }
}
