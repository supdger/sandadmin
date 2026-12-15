<?php

declare(strict_types=1);

namespace plugin\sandoa\app\service;

use PDOException;
use plugin\sandoa\app\contract\SpatialUsageBridgeInterface;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\repository\OaRepository;
use plugin\sandoa\app\support\SnowflakeIdGenerator;

final class ContractService
{
    private const STATUSES = ['draft', 'active', 'renewed', 'early_terminated', 'expired', 'terminated'];

    public function __construct(
        private readonly OaRepository $repository,
        private readonly SnowflakeIdGenerator $ids,
        private readonly SpatialUsageBridgeInterface $spatialBridge,
    ) {
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function create(array $input, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($input): array {
            $data = $this->validateContract($input);
            $assetIds = $this->assetIds($input['asset_ids'] ?? []);
            $assets = $this->validAssets($assetIds);
            $id = $this->ids->next();
            $now = gmdate('Y-m-d H:i:s');
            try {
                $this->repository->insertContract([
                    'id' => $id,
                    'contract_no' => $data['contract_no'],
                    'tenant_name' => $data['tenant_name'],
                    'tenant_contact' => $data['tenant_contact'],
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'rent_amount' => $data['rent_amount'],
                    'deposit_amount' => $data['deposit_amount'],
                    'contract_status' => 'draft',
                    'parent_contract_id' => null,
                    'terminated_at' => null,
                    'terminate_reason' => null,
                    'remark' => $data['remark'],
                    'create_time' => $now,
                    'update_time' => null,
                    'delete_time' => null,
                ]);
                $this->insertItems($id, $assets, $data['start_date'], $data['end_date'], $now);
            } catch (PDOException $error) {
                if (str_starts_with((string) $error->getCode(), '23')) {
                    throw OaException::conflict('OA_CONTRACT_NO_TAKEN', '合同编号已经存在');
                }
                throw $error;
            }

            return $this->detail($id);
        });
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function update(int $id, array $input, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($id, $input): array {
            $current = $this->mustGet($id, true);
            if (($current['contract_status'] ?? '') !== 'draft') {
                throw OaException::conflict('OA_CONTRACT_NOT_DRAFT', '只有草稿合同能整体编辑');
            }
            $data = $this->validateContract(array_merge($current, $input));
            $sameNo = $this->repository->findContractByNo($data['contract_no']);
            if ($sameNo !== null && (int) $sameNo['id'] !== $id) {
                throw OaException::conflict('OA_CONTRACT_NO_TAKEN', '合同编号已经存在');
            }
            $assetIds = array_key_exists('asset_ids', $input) ? $this->assetIds($input['asset_ids']) : array_map(static fn(array $row): int => (int) $row['asset_id'], $this->repository->contractItems($id));
            $assets = $this->validAssets($assetIds);
            $now = gmdate('Y-m-d H:i:s');
            $this->repository->updateContract($id, [
                'contract_no' => $data['contract_no'],
                'tenant_name' => $data['tenant_name'],
                'tenant_contact' => $data['tenant_contact'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'rent_amount' => $data['rent_amount'],
                'deposit_amount' => $data['deposit_amount'],
                'remark' => $data['remark'],
                'update_time' => $now,
            ]);
            if (array_key_exists('asset_ids', $input)) {
                $oldItems = $this->repository->contractItems($id, true);
                foreach ($oldItems as $item) {
                    $this->repository->releaseContractItem((int) $item['id'], $now);
                }
                $this->insertItems($id, $assets, $data['start_date'], $data['end_date'], $now);
            }

            return $this->detail($id);
        });
    }

    public function delete(int $id, OaActor $actor): void
    {
        OaTransaction::run($this->repository->pdo(), function () use ($id): void {
            $contract = $this->mustGet($id, true);
            if (($contract['contract_status'] ?? '') !== 'draft') {
                throw OaException::conflict('OA_CONTRACT_NOT_DRAFT', '只有草稿合同能删除');
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->repository->updateContract($id, ['delete_time' => $now, 'update_time' => $now]);
        });
    }

    /** 生效：同一事务内锁合同与资产、查重叠、写占用登记、写日志。 */
    public function activate(int $id, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($id, $actor): array {
            $contract = $this->mustGet($id, true);
            if (($contract['contract_status'] ?? '') !== 'draft') {
                throw OaException::conflict('OA_CONTRACT_STATE_INVALID', '只有草稿合同能生效');
            }
            $items = $this->repository->contractItems($id);
            if ($items === []) {
                throw OaException::conflict('OA_CONTRACT_ASSET_REQUIRED', '合同至少关联一个房间资产');
            }
            $assetIds = array_map(static fn(array $row): int => (int) $row['asset_id'], $items);
            $this->repository->lockAssets($assetIds);
            foreach ($items as $item) {
                $overlaps = $this->repository->overlappingActiveItems(
                    (int) $item['asset_id'],
                    (string) $item['item_start_date'],
                    (string) $item['item_end_date'],
                    $id,
                );
                if ($overlaps !== []) {
                    throw OaException::conflict('OA_ASSET_LEASE_OVERLAP', '同一房间在重叠租期内不能重复出租');
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->repository->updateContract($id, ['contract_status' => 'active', 'update_time' => $now]);
            foreach ($items as $item) {
                $this->spatialBridge->register(
                    $this->repository->pdo(),
                    (int) $item['spatial_node_id'],
                    'oa_contract',
                    $id,
                    'block_all',
                );
                $this->writeLog((int) $item['asset_id'], $id, 'activate', 'draft', 'active', '合同生效', $actor->name, $now);
                $asset = $this->repository->findAsset((int) $item['asset_id']);
                if (is_array($asset) && ($asset['manual_lease_status'] ?? null) === null && !$this->bool($asset['is_self_use'] ?? false)) {
                    $this->repository->updateAsset((int) $item['asset_id'], ['status' => 'leased', 'update_time' => $now]);
                }
            }

            return $this->detail($id);
        });
    }

    /** 续租：原合同转 renewed，新合同在同一事务内生效。 */
    public function renew(int $id, array $input, OaActor $actor): array
    {
        return OaTransaction::run($this->repository->pdo(), function () use ($id, $input, $actor): array {
            $old = $this->mustGet($id, true);
            if (($old['contract_status'] ?? '') !== 'active') {
                throw OaException::conflict('OA_CONTRACT_STATE_INVALID', '只有生效合同能续租');
            }
            $data = $this->validateContract(array_merge($old, $input, [
                'contract_no' => $input['contract_no'] ?? ((string) $old['contract_no'] . '-R' . gmdate('YmdHis')),
            ]));
            if ($data['start_date'] <= (string) $old['end_date']) {
                throw OaException::invalid(['start_date' => ['续租开始日期必须晚于原合同结束日期']]);
            }
            $items = $this->repository->contractItems($id);
            if ($items === []) {
                throw OaException::conflict('OA_CONTRACT_ASSET_REQUIRED', '合同至少关联一个房间资产');
            }
            $assetIds = array_map(static fn(array $row): int => (int) $row['asset_id'], $items);
            $this->repository->lockAssets($assetIds);
            foreach ($items as $item) {
                $overlaps = $this->repository->overlappingActiveItems(
                    (int) $item['asset_id'],
                    $data['start_date'],
                    $data['end_date'],
                    $id,
                );
                if ($overlaps !== []) {
                    throw OaException::conflict('OA_ASSET_LEASE_OVERLAP', '续租租期与其他生效合同重叠');
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            $newId = $this->ids->next();
            $this->repository->insertContract([
                'id' => $newId,
                'contract_no' => $data['contract_no'],
                'tenant_name' => $data['tenant_name'],
                'tenant_contact' => $data['tenant_contact'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'rent_amount' => $data['rent_amount'],
                'deposit_amount' => $data['deposit_amount'],
                'contract_status' => 'active',
                'parent_contract_id' => $id,
                'terminated_at' => null,
                'terminate_reason' => null,
                'remark' => $data['remark'],
                'create_time' => $now,
                'update_time' => null,
                'delete_time' => null,
            ]);
            $assets = $this->validAssets($assetIds);
            $this->insertItems($newId, $assets, $data['start_date'], $data['end_date'], $now);
            $this->repository->updateContract($id, ['contract_status' => 'renewed', 'update_time' => $now]);
            foreach ($items as $item) {
                $this->spatialBridge->release($this->repository->pdo(), (int) $item['spatial_node_id'], 'oa_contract', $id);
                $this->spatialBridge->register($this->repository->pdo(), (int) $item['spatial_node_id'], 'oa_contract', $newId, 'block_all');
                $this->repository->releaseContractItem((int) $item['id'], $now);
                $this->writeLog((int) $item['asset_id'], $id, 'renew', 'active', 'renewed', '合同续租', $actor->name, $now);
                $this->writeLog((int) $item['asset_id'], $newId, 'renew', null, 'active', '续租合同生效', $actor->name, $now);
            }

            return $this->detail($newId);
        });
    }

    /** 提前退租；asset_ids 为空表示整份合同退租，否则只释放指定房间。 */
    public function earlyTerminate(int $id, array $assetIds, string $reason, OaActor $actor): array
    {
        return $this->terminateInternal($id, $assetIds, $reason, $actor, 'early_terminated', 'early_terminate');
    }

    /** 管理员终止合同并释放全部房间。 */
    public function terminate(int $id, string $reason, OaActor $actor): array
    {
        return $this->terminateInternal($id, [], $reason, $actor, 'terminated', 'terminate');
    }

    /** @param array<string, mixed> $query */
    public function search(array $query): array
    {
        $result = $this->repository->searchContracts($query);
        foreach ($result['items'] as $index => $contract) {
            $result['items'][$index]['assets'] = $this->repository->contractItemsWithAssets((int) $contract['id']);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function detail(int $id): array
    {
        $contract = $this->mustGet($id);
        $contract['assets'] = $this->repository->contractItemsWithAssets($id);

        return $contract;
    }

    /** @return array<string, mixed> */
    private function terminateInternal(int $id, array $assetIds, string $reason, OaActor $actor, string $targetStatus, string $action): array
    {
        if (trim($reason) === '') {
            throw OaException::invalid(['reason' => ['请填写原因']]);
        }
        if (!in_array($targetStatus, self::STATUSES, true)) {
            throw new \LogicException('未知合同目标状态');
        }

        return OaTransaction::run($this->repository->pdo(), function () use ($id, $assetIds, $reason, $actor, $targetStatus, $action): array {
            $contract = $this->mustGet($id, true);
            if (($contract['contract_status'] ?? '') !== 'active') {
                throw OaException::conflict('OA_CONTRACT_STATE_INVALID', '只有生效合同能退租或终止');
            }
            $items = $this->repository->contractItems($id);
            $wanted = array_values(array_unique(array_map('intval', $assetIds)));
            if ($wanted !== []) {
                $items = array_values(array_filter($items, static fn(array $item): bool => in_array((int) $item['asset_id'], $wanted, true)));
                if ($items === []) {
                    throw OaException::invalid(['asset_ids' => ['所选资产不在合同内']]);
                }
            }
            if ($items === []) {
                throw OaException::conflict('OA_CONTRACT_ASSET_REQUIRED', '合同没有可释放的房间资产');
            }
            $now = gmdate('Y-m-d H:i:s');
            $allOpenItems = $this->repository->contractItems($id);
            $loggedStatus = count($allOpenItems) > count($items) ? 'active' : $targetStatus;
            foreach ($items as $item) {
                $this->repository->releaseContractItem((int) $item['id'], $now);
                $this->spatialBridge->release($this->repository->pdo(), (int) $item['spatial_node_id'], 'oa_contract', $id);
                $this->writeLog((int) $item['asset_id'], $id, $action, 'active', $loggedStatus, trim($reason), $actor->name, $now);
                $asset = $this->repository->findAsset((int) $item['asset_id']);
                if (is_array($asset) && ($asset['manual_lease_status'] ?? null) === null && !$this->bool($asset['is_self_use'] ?? false)) {
                    $this->repository->updateAsset((int) $item['asset_id'], ['status' => 'vacant', 'update_time' => $now]);
                }
            }
            $remaining = $this->repository->contractItems($id);
            if ($remaining === []) {
                $this->repository->updateContract($id, [
                    'contract_status' => $targetStatus,
                    'terminated_at' => $now,
                    'terminate_reason' => trim($reason),
                    'update_time' => $now,
                ]);
            }

            return $this->detail($id);
        });
    }

    /** @param list<array<string, mixed>> $assets */
    private function insertItems(int $contractId, array $assets, string $startDate, string $endDate, string $now): void
    {
        foreach ($assets as $asset) {
            $this->repository->insertContractAsset([
                'id' => $this->ids->next(),
                'contract_id' => $contractId,
                'asset_id' => (int) $asset['id'],
                'spatial_node_id' => (int) $asset['spatial_node_id'],
                'item_start_date' => $startDate,
                'item_end_date' => $endDate,
                'released_at' => null,
                'create_time' => $now,
                'update_time' => null,
                'delete_time' => null,
            ]);
        }
    }

    /** @return list<int> */
    private function assetIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw OaException::invalid(['asset_ids' => ['请选择房间资产']]);
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $ids[] = $value;
            } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                $ids[] = (int) $value;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            throw OaException::invalid(['asset_ids' => ['请至少选择一个房间资产']]);
        }

        return $ids;
    }

    /** @param list<int> $ids @return list<array<string, mixed>> */
    private function validAssets(array $ids): array
    {
        $assets = [];
        foreach ($ids as $id) {
            $asset = $this->repository->findAsset($id);
            if (!is_array($asset)) {
                throw OaException::invalid(['asset_ids' => ['有房间资产不存在']]);
            }
            if (($asset['asset_type'] ?? '') !== 'room') {
                throw OaException::invalid(['asset_ids' => ['合同只能关联房间资产']]);
            }
            if (($asset['spatial_node_id'] ?? null) === null) {
                throw OaException::invalid(['asset_ids' => ['房间资产必须先绑定空间节点']]);
            }
            $assets[] = $asset;
        }

        return $assets;
    }

    /** @param array<string, mixed> $input @return array{contract_no:string,tenant_name:string,tenant_contact:?string,start_date:string,end_date:string,rent_amount:string,deposit_amount:string,remark:?string} */
    private function validateContract(array $input): array
    {
        $fields = [];
        $contractNo = trim((string) ($input['contract_no'] ?? ''));
        if ($contractNo === '' || strlen($contractNo) > 64) {
            $fields['contract_no'] = ['请填写 64 字以内的合同编号'];
        }
        $tenantName = trim((string) ($input['tenant_name'] ?? ''));
        if ($tenantName === '' || strlen($tenantName) > 128) {
            $fields['tenant_name'] = ['请填写 128 字以内的租户名称'];
        }
        $start = $this->date($input['start_date'] ?? null);
        $end = $this->date($input['end_date'] ?? null);
        if ($start === null) {
            $fields['start_date'] = ['开始日期不正确'];
        }
        if ($end === null) {
            $fields['end_date'] = ['结束日期不正确'];
        }
        if ($start !== null && $end !== null && $end < $start) {
            $fields['end_date'] = ['结束日期不能早于开始日期'];
        }
        foreach (['rent_amount' => '租金', 'deposit_amount' => '押金'] as $key => $label) {
            $value = $input[$key] ?? 0;
            if (!is_numeric($value) || (float) $value < 0) {
                $fields[$key] = [$label . '必须是不小于 0 的数字'];
            }
        }
        if ($fields !== []) {
            throw OaException::invalid($fields);
        }

        return [
            'contract_no' => $contractNo,
            'tenant_name' => $tenantName,
            'tenant_contact' => isset($input['tenant_contact']) && trim((string) $input['tenant_contact']) !== '' ? trim((string) $input['tenant_contact']) : null,
            'start_date' => (string) $start,
            'end_date' => (string) $end,
            'rent_amount' => number_format((float) ($input['rent_amount'] ?? 0), 2, '.', ''),
            'deposit_amount' => number_format((float) ($input['deposit_amount'] ?? 0), 2, '.', ''),
            'remark' => isset($input['remark']) && trim((string) $input['remark']) !== '' ? trim((string) $input['remark']) : null,
        ];
    }

    private function date(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = substr(trim($value), 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function mustGet(int $id, bool $forUpdate = false): array
    {
        $row = $this->repository->findContract($id, $forUpdate);
        if ($row === null) {
            throw OaException::notFound('合同');
        }

        return $row;
    }

    private function writeLog(int $assetId, int $contractId, string $action, ?string $old, ?string $new, string $reason, string $operator, string $now): void
    {
        $this->repository->insertLog([
            'id' => $this->ids->next(),
            'asset_id' => $assetId,
            'contract_id' => $contractId,
            'action' => $action,
            'old_status' => $old,
            'new_status' => $new,
            'reason' => $reason,
            'operator' => $operator,
            'create_time' => $now,
            'update_time' => null,
            'delete_time' => null,
        ]);
    }

    private function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }
}
