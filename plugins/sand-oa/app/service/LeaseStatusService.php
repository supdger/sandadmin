<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

use plugin\sandoa\app\contract\SpatialUsageBridgeInterface;
use plugin\sandoa\app\domain\LeaseStatusCalculator;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\repository\OaRepository;
use plugin\sandoa\app\support\BusinessClock;
use plugin\sandoa\app\support\SnowflakeIdGenerator;

final class LeaseStatusService
{
    public function __construct(
        private readonly OaRepository $repository,
        private readonly SnowflakeIdGenerator $ids,
        private readonly LeaseStatusCalculator $calculator,
        private readonly SpatialUsageBridgeInterface $spatialBridge,
    ) {
    }

    /** 手动覆盖；status 为 null 表示恢复自动核算。 */
    public function override(int $assetId, ?string $status, string $reason, OaActor $actor): array
    {
        if ($status !== null && !in_array($status, LeaseStatusCalculator::STATUSES, true)) {
            throw OaException::invalid(['lease_status' => ['租赁状态不正确']]);
        }
        if (trim($reason) === '') {
            throw OaException::invalid(['reason' => ['请填写调整原因']]);
        }

        return OaTransaction::run($this->repository->pdo(), function () use ($assetId, $status, $reason, $actor): array {
            $asset = $this->repository->findAsset($assetId, true);
            if ($asset === null) {
                throw OaException::notFound('资产');
            }
            $automatic = $this->automaticStatus($asset);
            $old = $this->calculator->finalStatus($asset, $automatic);
            $new = $status ?? $automatic;
            $now = gmdate('Y-m-d H:i:s');
            $this->repository->updateAsset($assetId, [
                'manual_lease_status' => $status,
                'manual_status_reason' => $status === null ? null : trim($reason),
                'manual_status_by' => $status === null ? null : $actor->name,
                'manual_status_at' => $status === null ? null : $now,
                'status' => $new,
                'update_time' => $now,
            ]);
            $this->repository->insertLog([
                'id' => $this->ids->next(),
                'asset_id' => $assetId,
                'contract_id' => null,
                'action' => $status === null ? 'restore_auto' : 'manual_override',
                'old_status' => $old,
                'new_status' => $new,
                'reason' => trim($reason),
                'operator' => $actor->name,
                'create_time' => $now,
                'update_time' => null,
                'delete_time' => null,
            ]);

            $fresh = $this->repository->findAsset($assetId);
            return $this->assetStatusPayload(is_array($fresh) ? $fresh : $asset);
        });
    }

    /** @param array<string, mixed> $asset */
    public function automaticStatus(array $asset, ?\DateTimeImmutable $now = null): string
    {
        $businessNow = $now instanceof \DateTimeImmutable ? $now->setTimezone(new \DateTimeZone('Asia/Shanghai')) : null;
        $today = $businessNow instanceof \DateTimeImmutable ? $businessNow->format('Y-m-d') : BusinessClock::today();
        $contracts = $this->repository->activeContractsForAsset((int) $asset['id'], $today);

        return $this->calculator->automatic($asset, $contracts, $businessNow);
    }

    /** @param array<string, mixed> $asset @return array<string, mixed> */
    public function assetStatusPayload(array $asset): array
    {
        $automatic = $this->automaticStatus($asset);
        $final = $this->calculator->finalStatus($asset, $automatic);

        return [
            'asset_id' => (string) $asset['id'],
            'lease_status' => $final,
            'automatic_status' => $automatic,
            'manual_lease_status' => $asset['manual_lease_status'] ?? null,
            'color_semantic' => $this->calculator->colorSemantic($final),
        ];
    }

    /** @param list<int> $nodeIds @return list<array<string, mixed>> */
    public function batchBySpatialNodes(array $nodeIds): array
    {
        $assets = $this->repository->assetsBySpatialNodes($nodeIds);
        $byNode = [];
        foreach ($assets as $asset) {
            $node = (int) ($asset['spatial_node_id'] ?? 0);
            if ($node > 0) {
                $byNode[$node] = $asset;
            }
        }
        $today = BusinessClock::today();
        $assetIds = array_map(static fn(array $asset): int => (int) $asset['id'], $assets);
        $contracts = $this->repository->activeContractsForAssets($assetIds, $today);
        $contractsByAsset = [];
        foreach ($contracts as $contract) {
            $assetId = (int) ($contract['item_asset_id'] ?? 0);
            $contractsByAsset[$assetId][] = $contract;
        }
        $items = [];
        foreach (array_values(array_unique(array_map('intval', $nodeIds))) as $nodeId) {
            $asset = $byNode[$nodeId] ?? null;
            if (!is_array($asset)) {
                $items[] = [
                    'spatial_node_id' => (string) $nodeId,
                    'bound' => false,
                    'lease_status' => 'vacant',
                    'color_semantic' => $this->calculator->colorSemantic('vacant'),
                    'asset' => null,
                    'contract' => null,
                ];
                continue;
            }
            $assetContracts = $contractsByAsset[(int) $asset['id']] ?? [];
            $automatic = $this->calculator->automatic($asset, $assetContracts);
            $final = $this->calculator->finalStatus($asset, $automatic);
            $current = $assetContracts[0] ?? null;
            $items[] = [
                'spatial_node_id' => (string) $nodeId,
                'bound' => true,
                'lease_status' => $final,
                'automatic_status' => $automatic,
                'manual_lease_status' => $asset['manual_lease_status'] ?? null,
                'color_semantic' => $this->calculator->colorSemantic($final),
                'asset' => [
                    'id' => (string) $asset['id'],
                    'asset_code' => (string) $asset['asset_code'],
                    'asset_name' => (string) $asset['asset_name'],
                    'asset_type' => (string) $asset['asset_type'],
                    'area' => isset($asset['area']) ? (string) $asset['area'] : null,
                    'is_self_use' => $this->bool($asset['is_self_use'] ?? false),
                ],
                'contract' => is_array($current) ? [
                    'id' => (string) $current['id'],
                    'contract_no' => (string) $current['contract_no'],
                    'tenant_name' => (string) $current['tenant_name'],
                    'start_date' => (string) $current['start_date'],
                    'end_date' => (string) $current['end_date'],
                    'contract_status' => (string) $current['contract_status'],
                ] : null,
            ];
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    public function logs(int $assetId): array
    {
        return $this->repository->logsForAsset($assetId);
    }

    /** 自动到期闭账：释放合同占用并写日志；房态本身始终实时核算。 */
    public function closeExpired(string $operator = 'system'): int
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($operator): int {
            $today = BusinessClock::today();
            $contracts = $this->repository->dueActiveContracts($today);
            $now = gmdate('Y-m-d H:i:s');
            $closed = 0;
            foreach ($contracts as $contract) {
                $contractId = (int) $contract['id'];
                $locked = $this->repository->findContract($contractId, true);
                if (!is_array($locked) || ($locked['contract_status'] ?? '') !== 'active' || (string) $locked['end_date'] >= $today) {
                    continue;
                }
                $items = $this->repository->contractItems($contractId);
                $this->repository->releaseOpenItems($contractId, $now);
                $closedStatus = $this->repository->hasActiveChildContract($contractId) ? 'renewed' : 'expired';
                $this->repository->updateContract($contractId, [
                    'contract_status' => $closedStatus,
                    'update_time' => $now,
                ]);
                $closed++;
                foreach ($items as $item) {
                    $nodeId = (int) ($item['spatial_node_id'] ?? 0);
                    if ($nodeId > 0) {
                        $this->spatialBridge->release($this->repository->pdo(), $nodeId, 'oa_contract', $contractId);
                    }
                    $this->repository->insertLog([
                        'id' => $this->ids->next(),
                        'asset_id' => (int) $item['asset_id'],
                        'contract_id' => $contractId,
                        'action' => 'auto_expire',
                        'old_status' => 'active',
                        'new_status' => $closedStatus,
                        'reason' => '合同到期自动结案',
                        'operator' => $operator,
                        'create_time' => $now,
                        'update_time' => null,
                        'delete_time' => null,
                    ]);
                }
            }

            return $closed;
        });
    }

    private function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }
}
