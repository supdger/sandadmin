<?php

declare(strict_types=1);

namespace plugin\sandoa\app\repository;

use PDO;
use plugin\sandoa\app\support\BusinessClock;

/** oa_* 表仓储：字段名单点白名单，所有输入都走参数绑定。 */
final class OaRepository
{
    private const ASSET_COLUMNS = 'id, asset_code, asset_name, asset_type, spatial_node_id, binding_key, area, is_self_use, manual_lease_status, manual_status_reason, manual_status_by, manual_status_at, status, remark, create_time, update_time, delete_time';
    private const CONTRACT_COLUMNS = 'id, contract_no, tenant_name, tenant_contact, start_date, end_date, rent_amount, deposit_amount, contract_status, parent_contract_id, terminated_at, terminate_reason, remark, create_time, update_time, delete_time';
    private const ITEM_COLUMNS = 'id, contract_id, asset_id, spatial_node_id, item_start_date, item_end_date, released_at, create_time, update_time, delete_time';
    private const LOG_COLUMNS = 'id, asset_id, contract_id, action, old_status, new_status, reason, operator, create_time, update_time, delete_time';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<string, mixed> $data */
    public function insertAsset(array $data): void
    {
        $this->insert('oa_assets', [
            'id', 'asset_code', 'asset_name', 'asset_type', 'spatial_node_id', 'binding_key', 'area',
            'is_self_use', 'manual_lease_status', 'manual_status_reason', 'manual_status_by', 'manual_status_at',
            'status', 'remark', 'create_time', 'update_time', 'delete_time',
        ], $data);
    }

    /** @param array<string, mixed> $data */
    public function insertContract(array $data): void
    {
        $this->insert('oa_contracts', [
            'id', 'contract_no', 'tenant_name', 'tenant_contact', 'start_date', 'end_date', 'rent_amount',
            'deposit_amount', 'contract_status', 'parent_contract_id', 'terminated_at', 'terminate_reason',
            'remark', 'create_time', 'update_time', 'delete_time',
        ], $data);
    }

    /** @param array<string, mixed> $data */
    public function insertContractAsset(array $data): void
    {
        $this->insert('oa_contract_assets', [
            'id', 'contract_id', 'asset_id', 'spatial_node_id', 'item_start_date', 'item_end_date',
            'released_at', 'create_time', 'update_time', 'delete_time',
        ], $data);
    }

    /** @param array<string, mixed> $data */
    public function insertLog(array $data): void
    {
        $this->insert('oa_lease_status_logs', [
            'id', 'asset_id', 'contract_id', 'action', 'old_status', 'new_status', 'reason', 'operator',
            'create_time', 'update_time', 'delete_time',
        ], $data);
    }

    /** @return array<string, mixed>|null */
    public function findAsset(int $id, bool $forUpdate = false): ?array
    {
        return $this->findOne('oa_assets', $id, $forUpdate);
    }

    /** @return array<string, mixed>|null */
    public function findContract(int $id, bool $forUpdate = false): ?array
    {
        return $this->findOne('oa_contracts', $id, $forUpdate);
    }

    /** @return array<string, mixed>|null */
    public function findAssetByCode(string $assetCode): ?array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::ASSET_COLUMNS . ' FROM oa_assets WHERE asset_code = ? AND delete_time IS NULL LIMIT 1');
        $statement->execute([$assetCode]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findContractByNo(string $contractNo): ?array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::CONTRACT_COLUMNS . ' FROM oa_contracts WHERE contract_no = ? AND delete_time IS NULL LIMIT 1');
        $statement->execute([$contractNo]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findAssetByNode(int $spatialNodeId): ?array
    {
        $statement = $this->pdo->prepare('SELECT ' . self::ASSET_COLUMNS . ' FROM oa_assets WHERE binding_key = ? AND delete_time IS NULL LIMIT 1');
        $statement->execute([$spatialNodeId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function searchAssets(array $filters): array
    {
        [$where, $params] = $this->assetWhere($filters);
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['page_size'] ?? 20)));
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM oa_assets ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = 'SELECT ' . self::ASSET_COLUMNS . ' FROM oa_assets ' . $where . ' ORDER BY id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return ['items' => $statement->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function searchContracts(array $filters): array
    {
        $where = 'WHERE delete_time IS NULL';
        $params = [];
        if (is_string($filters['keyword'] ?? null) && trim((string) $filters['keyword']) !== '') {
            $where .= ' AND (contract_no LIKE ? OR tenant_name LIKE ?)';
            $keyword = '%' . trim((string) $filters['keyword']) . '%';
            $params[] = $keyword;
            $params[] = $keyword;
        }
        if (is_string($filters['contract_status'] ?? null) && (string) $filters['contract_status'] !== '') {
            $where .= ' AND contract_status = ?';
            $params[] = (string) $filters['contract_status'];
        }
        $page = max(1, (int) ($filters['page'] ?? 1));
        $pageSize = min(100, max(1, (int) ($filters['page_size'] ?? 20)));
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM oa_contracts ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $sql = 'SELECT ' . self::CONTRACT_COLUMNS . ' FROM oa_contracts ' . $where . ' ORDER BY id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return ['items' => $statement->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'page_size' => $pageSize];
    }

    /** @param array<string, mixed> $patch */
    public function updateAsset(int $id, array $patch): void
    {
        $this->updateById('oa_assets', $id, $patch, [
            'asset_code', 'asset_name', 'asset_type', 'spatial_node_id', 'binding_key', 'area', 'is_self_use',
            'manual_lease_status', 'manual_status_reason', 'manual_status_by', 'manual_status_at', 'status', 'remark',
            'update_time', 'delete_time',
        ]);
    }

    /** @param array<string, mixed> $patch */
    public function updateContract(int $id, array $patch): void
    {
        $this->updateById('oa_contracts', $id, $patch, [
            'contract_no', 'tenant_name', 'tenant_contact', 'start_date', 'end_date', 'rent_amount', 'deposit_amount',
            'contract_status', 'parent_contract_id', 'terminated_at', 'terminate_reason', 'remark', 'update_time', 'delete_time',
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function contractItems(int $contractId, bool $includeReleased = false): array
    {
        $sql = 'SELECT ' . self::ITEM_COLUMNS . ' FROM oa_contract_assets WHERE contract_id = ? AND delete_time IS NULL';
        if (!$includeReleased) {
            $sql .= ' AND released_at IS NULL';
        }
        $sql .= ' ORDER BY asset_id ASC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$contractId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function contractItemsWithAssets(int $contractId): array
    {
        $sql = 'SELECT i.id, i.contract_id, i.asset_id, i.spatial_node_id, i.item_start_date, i.item_end_date, i.released_at, i.create_time, i.update_time, i.delete_time, a.asset_code, a.asset_name, a.asset_type, a.area FROM oa_contract_assets i'
            . ' INNER JOIN oa_assets a ON a.id = i.asset_id AND a.delete_time IS NULL'
            . ' WHERE i.contract_id = ? AND i.delete_time IS NULL ORDER BY i.asset_id ASC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$contractId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 生效合同内的资产重叠。资产行已在外层按升序锁定；本查询只负责判定。
     * @return list<array<string, mixed>>
     */
    public function overlappingActiveItems(int $assetId, string $startDate, string $endDate, ?int $excludeContractId = null): array
    {
        $sql = 'SELECT i.id, i.contract_id, i.asset_id, i.spatial_node_id, i.item_start_date, i.item_end_date, i.released_at, i.create_time, i.update_time, i.delete_time, c.contract_no, c.contract_status FROM oa_contract_assets i'
            . ' INNER JOIN oa_contracts c ON c.id = i.contract_id AND c.delete_time IS NULL'
            . ' WHERE i.asset_id = ? AND i.delete_time IS NULL AND i.released_at IS NULL'
            . ' AND c.contract_status = ? AND i.item_start_date <= ? AND i.item_end_date >= ?';
        $params = [$assetId, 'active', $endDate, $startDate];
        if ($excludeContractId !== null) {
            $sql .= ' AND c.id <> ?';
            $params[] = $excludeContractId;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasActiveContract(int $assetId): bool
    {
        $sql = 'SELECT c.id FROM oa_contracts c'
            . ' INNER JOIN oa_contract_assets i ON i.contract_id = c.id AND i.delete_time IS NULL AND i.released_at IS NULL'
            . ' WHERE i.asset_id = ? AND c.delete_time IS NULL AND c.contract_status = ? LIMIT 1';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$assetId, 'active']);

        return $statement->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** @return list<array<string, mixed>> */
    public function activeContractsForAsset(int $assetId, string $date): array
    {
        $sql = 'SELECT c.id, c.contract_no, c.tenant_name, c.tenant_contact, c.start_date, c.end_date, c.rent_amount, c.deposit_amount, c.contract_status, c.parent_contract_id, c.terminated_at, c.terminate_reason, c.remark, c.create_time, c.update_time, c.delete_time, i.item_start_date, i.item_end_date FROM oa_contracts c'
            . ' INNER JOIN oa_contract_assets i ON i.contract_id = c.id AND i.delete_time IS NULL AND i.released_at IS NULL'
            . ' WHERE i.asset_id = ? AND c.delete_time IS NULL AND c.contract_status = ?'
            . ' AND i.item_start_date <= ? AND i.item_end_date >= ?'
            . ' ORDER BY c.end_date ASC, c.id ASC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$assetId, 'active', $date, $date]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function activeContractsForAssets(array $assetIds, string $date): array
    {
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        if ($assetIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($assetIds), '?'));
        $sql = 'SELECT c.id, c.contract_no, c.tenant_name, c.tenant_contact, c.start_date, c.end_date, c.rent_amount, c.deposit_amount, c.contract_status, c.parent_contract_id, c.terminated_at, c.terminate_reason, c.remark, c.create_time, c.update_time, c.delete_time, i.asset_id AS item_asset_id, i.item_start_date, i.item_end_date FROM oa_contracts c'
            . ' INNER JOIN oa_contract_assets i ON i.contract_id = c.id AND i.delete_time IS NULL AND i.released_at IS NULL'
            . ' WHERE i.asset_id IN (' . $marks . ') AND c.delete_time IS NULL AND c.contract_status = ?'
            . ' AND i.item_start_date <= ? AND i.item_end_date >= ?'
            . ' ORDER BY c.end_date ASC, c.id ASC';
        $params = array_merge($assetIds, ['active', $date, $date]);
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<int> $assetIds */
    public function lockAssets(array $assetIds): void
    {
        if (!$this->supportsRowLock()) {
            return;
        }
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        sort($assetIds, SORT_NUMERIC);
        if ($assetIds === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($assetIds), '?'));
        $statement = $this->pdo->prepare('SELECT id FROM oa_assets WHERE id IN (' . $marks . ') AND delete_time IS NULL ORDER BY id ASC FOR UPDATE');
        $statement->execute($assetIds);
        $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function releaseContractItem(int $itemId, string $releasedAt): void
    {
        $statement = $this->pdo->prepare('UPDATE oa_contract_assets SET released_at = ?, update_time = ? WHERE id = ? AND released_at IS NULL');
        $statement->execute([$releasedAt, $releasedAt, $itemId]);
    }

    public function releaseOpenItems(int $contractId, string $releasedAt): void
    {
        $statement = $this->pdo->prepare('UPDATE oa_contract_assets SET released_at = ?, update_time = ? WHERE contract_id = ? AND released_at IS NULL AND delete_time IS NULL');
        $statement->execute([$releasedAt, $releasedAt, $contractId]);
    }

    public function updateOpenItemDates(int $contractId, string $startDate, string $endDate, string $updateTime): void
    {
        $statement = $this->pdo->prepare('UPDATE oa_contract_assets SET item_start_date = ?, item_end_date = ?, update_time = ? WHERE contract_id = ? AND released_at IS NULL AND delete_time IS NULL');
        $statement->execute([$startDate, $endDate, $updateTime, $contractId]);
    }

    public function hasActiveChildContract(int $contractId): bool
    {
        $statement = $this->pdo->prepare("SELECT id FROM oa_contracts WHERE parent_contract_id = ? AND contract_status = 'active' AND delete_time IS NULL LIMIT 1");
        $statement->execute([$contractId]);

        return $statement->fetch(PDO::FETCH_ASSOC) !== false;
    }

    /** @return list<array<string, mixed>> */
    public function assetsBySpatialNodes(array $nodeIds): array
    {
        $nodeIds = array_values(array_unique(array_map('intval', $nodeIds)));
        if ($nodeIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($nodeIds), '?'));
        $statement = $this->pdo->prepare('SELECT ' . self::ASSET_COLUMNS . ' FROM oa_assets WHERE spatial_node_id IN (' . $marks . ') AND delete_time IS NULL ORDER BY id ASC');
        $statement->execute($nodeIds);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function logsForAsset(int $assetId, int $limit = 100): array
    {
        $limit = min(200, max(1, $limit));
        $statement = $this->pdo->prepare('SELECT ' . self::LOG_COLUMNS . ' FROM oa_lease_status_logs WHERE asset_id = ? AND delete_time IS NULL ORDER BY id DESC LIMIT ' . $limit);
        $statement->execute([$assetId]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function dueActiveContracts(string $today): array
    {
        $statement = $this->pdo->prepare("SELECT " . self::CONTRACT_COLUMNS . " FROM oa_contracts WHERE delete_time IS NULL AND contract_status = 'active' AND end_date < ? ORDER BY id ASC");
        $statement->execute([$today]);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $filters @return array{0:string,1:list<mixed>} */
    private function assetWhere(array $filters): array
    {
        $where = 'WHERE delete_time IS NULL';
        $params = [];
        if (is_string($filters['keyword'] ?? null) && trim((string) $filters['keyword']) !== '') {
            $where .= ' AND (asset_code LIKE ? OR asset_name LIKE ?)';
            $keyword = '%' . trim((string) $filters['keyword']) . '%';
            $params[] = $keyword;
            $params[] = $keyword;
        }
        if (is_string($filters['asset_type'] ?? null) && (string) $filters['asset_type'] !== '') {
            $where .= ' AND asset_type = ?';
            $params[] = (string) $filters['asset_type'];
        }
        if (is_string($filters['lease_status'] ?? null) && (string) $filters['lease_status'] !== '') {
            $today = BusinessClock::today();
            $boundary = BusinessClock::dateOffset(30);
            $activeExists = 'EXISTS (SELECT 1 FROM oa_contract_assets ai'
                . ' INNER JOIN oa_contracts ac ON ac.id = ai.contract_id AND ac.delete_time IS NULL'
                . ' WHERE ai.asset_id = oa_assets.id AND ai.delete_time IS NULL AND ai.released_at IS NULL'
                . ' AND ac.contract_status = ? AND ai.item_start_date <= ? AND ai.item_end_date >= ?';
            $where .= ' AND COALESCE(manual_lease_status, CASE'
                . " WHEN is_self_use THEN 'self_use'"
                . ' WHEN ' . $activeExists . ') THEN CASE'
                . ' WHEN EXISTS (SELECT 1 FROM oa_contract_assets ei'
                . ' INNER JOIN oa_contracts ec ON ec.id = ei.contract_id AND ec.delete_time IS NULL'
                . ' WHERE ei.asset_id = oa_assets.id AND ei.delete_time IS NULL AND ei.released_at IS NULL'
                . ' AND ec.contract_status = ? AND ei.item_start_date <= ? AND ei.item_end_date >= ? AND ei.item_end_date <= ?)'
                . " THEN 'expiring' ELSE 'leased' END"
                . " ELSE 'vacant' END) = ?";
            $params[] = 'active';
            $params[] = $today;
            $params[] = $today;
            $params[] = 'active';
            $params[] = $today;
            $params[] = $today;
            $params[] = $boundary;
            $params[] = (string) $filters['lease_status'];
        }

        return [$where, $params];
    }

    /** @param list<string> $allowed @param array<string, mixed> $data */
    private function insert(string $table, array $allowed, array $data): void
    {
        $columns = [];
        $params = [];
        foreach ($allowed as $column) {
            if (array_key_exists($column, $data)) {
                $columns[] = $column;
                $params[] = $data[$column];
            }
        }
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $this->pdo->prepare($sql)->execute($params);
    }

    /** @param list<string> $allowed @param array<string, mixed> $patch */
    private function updateById(string $table, int $id, array $patch, array $allowed): void
    {
        $sets = [];
        $params = [];
        foreach ($allowed as $column) {
            if (array_key_exists($column, $patch)) {
                $sets[] = $column . ' = ?';
                $params[] = $patch[$column];
            }
        }
        if ($sets === []) {
            return;
        }
        $params[] = $id;
        $this->pdo->prepare('UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    }

    /** @return array<string, mixed>|null */
    private function findOne(string $table, int $id, bool $forUpdate): ?array
    {
        $sql = 'SELECT ' . self::columnsFor($table) . ' FROM ' . $table . ' WHERE id = ? AND delete_time IS NULL';
        if ($forUpdate && $this->supportsRowLock()) {
            $sql .= ' FOR UPDATE';
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function columnsFor(string $table): string
    {
        return match ($table) {
            'oa_assets' => self::ASSET_COLUMNS,
            'oa_contracts' => self::CONTRACT_COLUMNS,
            default => throw new \InvalidArgumentException('未知表白名单'),
        };
    }

    private function supportsRowLock(): bool
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return in_array($driver, ['mysql', 'pgsql'], true);
    }
}
