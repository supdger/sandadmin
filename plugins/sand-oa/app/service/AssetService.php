<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

use PDOException;
use plugin\sandoa\app\contract\SpatialUsageBridgeInterface;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\repository\OaRepository;
use plugin\sandoa\app\support\SnowflakeIdGenerator;

final class AssetService
{
    private const TYPES = ['room', 'shop', 'office', 'parking', 'other'];

    public function __construct(
        private readonly OaRepository $repository,
        private readonly SnowflakeIdGenerator $ids,
        private readonly SpatialUsageBridgeInterface $spatialBridge,
    ) {
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function create(array $input, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($input, $actor): array {
            $data = $this->validateAsset($input, true);
            $nodeId = $data['spatial_node_id'];
            if ($nodeId !== null && $this->repository->findAssetByNode($nodeId) !== null) {
                throw OaException::conflict('OA_ASSET_NODE_BOUND', '这个空间节点已经绑定了其他资产');
            }
            if ($this->repository->findAssetByCode($data['asset_code']) !== null) {
                throw OaException::conflict('OA_ASSET_CODE_TAKEN', '资产编号已经存在');
            }
            $now = gmdate('Y-m-d H:i:s');
            $id = $this->ids->next();
            $row = [
                'id' => $id,
                'asset_code' => $data['asset_code'],
                'asset_name' => $data['asset_name'],
                'asset_type' => $data['asset_type'],
                'spatial_node_id' => $nodeId,
                'binding_key' => $nodeId,
                'area' => $data['area'],
                'is_self_use' => $data['is_self_use'] ? 1 : 0,
                'manual_lease_status' => null,
                'manual_status_reason' => null,
                'manual_status_by' => null,
                'manual_status_at' => null,
                'status' => $data['is_self_use'] ? 'self_use' : 'vacant',
                'remark' => $data['remark'],
                'create_time' => $now,
                'update_time' => null,
                'delete_time' => null,
            ];
            try {
                $this->repository->insertAsset($row);
            } catch (PDOException $error) {
                if ($this->isDuplicate($error)) {
                    throw OaException::conflict('OA_ASSET_CODE_TAKEN', '资产编号或空间节点绑定已经存在');
                }
                throw $error;
            }
            if ($nodeId !== null) {
                $this->spatialBridge->register($this->repository->pdo(), $nodeId, 'oa_asset', $id, 'block_delete');
            }

            return $this->mustGet($id);
        });
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function update(int $id, array $input, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($id, $input): array {
            $current = $this->mustGet($id, true);
            $data = $this->validateAsset(array_merge($current, $input), false);
            $oldNode = $this->nullableInt($current['spatial_node_id'] ?? null);
            $newNode = $data['spatial_node_id'];
            if ($oldNode !== null && $newNode !== $oldNode) {
                throw OaException::conflict('OA_ASSET_REBIND_FORBIDDEN', '房间资产绑定后不能随意改绑，请先停用并释放相关合同');
            }
            if ($newNode !== null && $newNode !== $oldNode && $this->repository->findAssetByNode($newNode) !== null) {
                throw OaException::conflict('OA_ASSET_NODE_BOUND', '这个空间节点已经绑定了其他资产');
            }
            $sameCode = $this->repository->findAssetByCode($data['asset_code']);
            if ($sameCode !== null && (int) $sameCode['id'] !== $id) {
                throw OaException::conflict('OA_ASSET_CODE_TAKEN', '资产编号已经存在');
            }
            $patch = [
                'asset_code' => $data['asset_code'],
                'asset_name' => $data['asset_name'],
                'asset_type' => $data['asset_type'],
                'spatial_node_id' => $newNode,
                'binding_key' => $newNode,
                'area' => $data['area'],
                'is_self_use' => $data['is_self_use'] ? 1 : 0,
                'remark' => $data['remark'],
                'update_time' => gmdate('Y-m-d H:i:s'),
            ];
            if (($current['manual_lease_status'] ?? null) === null) {
                $patch['status'] = $data['is_self_use'] ? 'self_use' : 'vacant';
            }
            $this->repository->updateAsset($id, $patch);
            if ($newNode !== null && $oldNode === null) {
                $this->spatialBridge->register($this->repository->pdo(), $newNode, 'oa_asset', $id, 'block_delete');
            }

            return $this->mustGet($id);
        });
    }

    public function delete(int $id, OaActor $actor): void
    {
        OaTransaction::run($this->repository->pdo(), function () use ($id): void {
            $asset = $this->mustGet($id, true);
            if ($this->repository->hasActiveContract($id)) {
                throw OaException::conflict('OA_ASSET_HAS_ACTIVE_CONTRACT', '资产还有生效合同，不能删除');
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->repository->updateAsset($id, [
                'delete_time' => $now,
                'binding_key' => null,
                'update_time' => $now,
            ]);
            $nodeId = $this->nullableInt($asset['spatial_node_id'] ?? null);
            if ($nodeId !== null) {
                $this->spatialBridge->release($this->repository->pdo(), $nodeId, 'oa_asset', $id);
            }
        });
    }

    /** @param array<string, mixed> $query */
    public function search(array $query): array
    {
        return $this->repository->searchAssets($query);
    }

    /** @return array<string, mixed> */
    public function mustGet(int $id, bool $forUpdate = false): array
    {
        $row = $this->repository->findAsset($id, $forUpdate);
        if ($row === null) {
            throw OaException::notFound('资产');
        }

        return $row;
    }

    /** @param array<string, mixed> $input @return array{asset_code:string,asset_name:string,asset_type:string,spatial_node_id:?int,area:?string,is_self_use:bool,remark:?string} */
    private function validateAsset(array $input, bool $creating): array
    {
        $fields = [];
        $assetCode = trim((string) ($input['asset_code'] ?? ''));
        if ($assetCode === '' || strlen($assetCode) > 64) {
            $fields['asset_code'] = ['请填写 64 字以内的资产编号'];
        }
        $assetName = trim((string) ($input['asset_name'] ?? ''));
        if ($assetName === '' || strlen($assetName) > 128) {
            $fields['asset_name'] = ['请填写 128 字以内的资产名称'];
        }
        $assetType = (string) ($input['asset_type'] ?? 'room');
        if (!in_array($assetType, self::TYPES, true)) {
            $fields['asset_type'] = ['资产类型不正确'];
        }
        $node = $this->nullableInt($input['spatial_node_id'] ?? null);
        if (($input['spatial_node_id'] ?? null) !== null && ($node === null || $node <= 0)) {
            $fields['spatial_node_id'] = ['空间节点 ID 必须是正整数'];
        }
        $area = $input['area'] ?? null;
        if ($area === '') {
            $area = null;
        }
        if ($area !== null && (!is_numeric($area) || (float) $area < 0)) {
            $fields['area'] = ['面积必须是不小于 0 的数字'];
        }
        if ($fields !== []) {
            throw OaException::invalid($fields);
        }

        return [
            'asset_code' => $assetCode,
            'asset_name' => $assetName,
            'asset_type' => $assetType,
            'spatial_node_id' => $node,
            'area' => $area === null ? null : number_format((float) $area, 2, '.', ''),
            'is_self_use' => filter_var($input['is_self_use'] ?? false, FILTER_VALIDATE_BOOL),
            'remark' => isset($input['remark']) && trim((string) $input['remark']) !== '' ? trim((string) $input['remark']) : null,
        ];
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return is_int($value) ? $value : null;
    }

    private function isDuplicate(PDOException $error): bool
    {
        return str_starts_with((string) $error->getCode(), '23');
    }
}
