<?php

declare(strict_types=1);

namespace plugin\sandoa\tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use plugin\sandoa\app\exception\OaException;
use plugin\sandoa\app\service\OaActor;
use plugin\sandoa\app\service\OaApplication;
use plugin\sandoa\tests\TestSchema;

final class SandOaIntegrationTest extends TestCase
{
    private PDO $pdo;
    private OaApplication $app;
    private OaActor $actor;

    protected function setUp(): void
    {
        $this->pdo = TestSchema::pdo();
        $this->app = new OaApplication($this->pdo);
        $this->actor = OaActor::fromArray(TestSchema::actor());
    }

    public function testAssetCrudAndDuplicateNodeBinding(): void
    {
        $asset = $this->createAsset(91001, 'A-101');
        self::assertSame('A-101', $asset['asset_code']);
        self::assertSame('vacant', $asset['status']);
        self::assertSame(91001, (int) $asset['spatial_node_id']);

        $updated = $this->app->assets->update((int) $asset['id'], [
            'asset_code' => 'A-101',
            'asset_name' => '101 房间',
            'asset_type' => 'room',
            'spatial_node_id' => '91001',
            'area' => '35.50',
            'is_self_use' => false,
            'remark' => '演示',
        ], $this->actor);
        self::assertSame('101 房间', $updated['asset_name']);

        $this->expectException(OaException::class);
        $this->expectExceptionMessage('这个空间节点已经绑定了其他资产');
        try {
            $this->createAsset(91001, 'A-102');
        } finally {
            $list = $this->app->assets->search(['page' => 1, 'page_size' => 20]);
            self::assertSame(1, $list['total']);
        }
    }

    public function testRebindBoundAssetIsRejected(): void
    {
        $asset = $this->createAsset(91011, 'A-111');
        $this->expectException(OaException::class);
        $this->expectExceptionMessage('不能随意改绑');
        $this->app->assets->update((int) $asset['id'], [
            'asset_code' => 'A-111',
            'asset_name' => '111 房间',
            'asset_type' => 'room',
            'spatial_node_id' => '91012',
        ], $this->actor);
    }

    public function testAssetWithFutureActiveContractCannotBeDeleted(): void
    {
        $asset = $this->createAsset(91501, 'A-FUTURE');
        $contract = $this->createContract((int) $asset['id'], 'FUTURE-001', TestSchema::date(5), TestSchema::date(30));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);
        $this->expectException(OaException::class);
        $this->expectExceptionMessage('资产还有生效合同');
        $this->app->assets->delete((int) $asset['id'], $this->actor);
    }

    public function testContractCrudActivateAndOverlapRejected(): void
    {
        $asset = $this->createAsset(92001, 'B-201');
        $contract = $this->createContract((int) $asset['id'], 'C-001', TestSchema::date(0), TestSchema::date(60));
        self::assertSame('draft', $contract['contract_status']);

        $active = $this->app->contracts->activate((int) $contract['id'], $this->actor);
        self::assertSame('active', $active['contract_status']);
        self::assertSame('leased', $this->app->assets->mustGet((int) $asset['id'])['status']);

        $overlap = $this->createContract((int) $asset['id'], 'C-002', TestSchema::date(10), TestSchema::date(70));
        try {
            $this->app->contracts->activate((int) $overlap['id'], $this->actor);
            self::fail('重叠租期不应该能生效');
        } catch (OaException $error) {
            self::assertSame('OA_ASSET_LEASE_OVERLAP', $error->errorCode);
        }

        $next = $this->createContract((int) $asset['id'], 'C-003', TestSchema::date(61), TestSchema::date(90));
        $activated = $this->app->contracts->activate((int) $next['id'], $this->actor);
        self::assertSame('active', $activated['contract_status']);
    }

    public function testAutomaticLeaseStatusExpiringAndSelfUse(): void
    {
        $expiringAsset = $this->createAsset(93001, 'C-301');
        $contract = $this->createContract((int) $expiringAsset['id'], 'C-EXP', TestSchema::date(-5), TestSchema::date(10));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([93001]);
        self::assertSame('expiring', $batch[0]['lease_status']);
        self::assertSame('orange', $batch[0]['color_semantic']);
        $filtered = $this->app->assets->search(['lease_status' => 'expiring', 'page' => 1, 'page_size' => 20]);
        self::assertSame(1, $filtered['total']);
        self::assertSame('C-301', $filtered['items'][0]['asset_code']);

        $selfUse = $this->createAsset(93002, 'C-302', true);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([93002, 93999]);
        self::assertSame('self_use', $batch[0]['lease_status']);
        self::assertFalse($batch[1]['bound']);
        self::assertSame('vacant', $batch[1]['lease_status']);
    }

    public function testRenewAndEarlyTerminateWriteLogsAndReleaseRoom(): void
    {
        $asset = $this->createAsset(94001, 'D-401');
        $contract = $this->createContract((int) $asset['id'], 'D-001', TestSchema::date(-10), TestSchema::date(5));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);

        $renewed = $this->app->contracts->renew((int) $contract['id'], [
            'contract_no' => 'D-001-R',
            'start_date' => TestSchema::date(6),
            'end_date' => TestSchema::date(90),
            'rent_amount' => '5000',
            'deposit_amount' => '5000',
        ], $this->actor);
        self::assertSame('active', $renewed['contract_status']);
        self::assertSame((string) $contract['id'], (string) $renewed['parent_contract_id']);
        self::assertSame('active', $this->app->contracts->detail((int) $contract['id'])['contract_status']);

        $intruder = $this->createContract((int) $asset['id'], 'D-001-X', TestSchema::date(0), TestSchema::date(4));
        try {
            $this->app->contracts->activate((int) $intruder['id'], $this->actor);
            self::fail('原合同租期内不应该能再出租');
        } catch (OaException $error) {
            self::assertSame('OA_ASSET_LEASE_OVERLAP', $error->errorCode);
        }

        $terminated = $this->app->contracts->earlyTerminate((int) $renewed['id'], [], '租户提前退租', $this->actor);
        self::assertSame('early_terminated', $terminated['contract_status']);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([94001]);
        self::assertSame('expiring', $batch[0]['lease_status']);
        $this->app->contracts->earlyTerminate((int) $contract['id'], [], '原合同也提前退租', $this->actor);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([94001]);
        self::assertSame('vacant', $batch[0]['lease_status']);

        $logs = $this->app->leaseStatuses->logs((int) $asset['id']);
        $actions = array_column($logs, 'action');
        self::assertContains('activate', $actions);
        self::assertContains('renew', $actions);
        self::assertContains('early_terminate', $actions);
    }

    public function testDraftDateEditUpdatesRoomReservationDates(): void
    {
        $asset = $this->createAsset(94101, 'D-DATE');
        $active = $this->createContract((int) $asset['id'], 'DATE-ACTIVE', TestSchema::date(20), TestSchema::date(25));
        $this->app->contracts->activate((int) $active['id'], $this->actor);
        $draft = $this->createContract((int) $asset['id'], 'DATE-DRAFT', TestSchema::date(0), TestSchema::date(10));
        $this->app->contracts->update((int) $draft['id'], [
            'start_date' => TestSchema::date(20),
            'end_date' => TestSchema::date(30),
        ], $this->actor);

        $this->expectException(OaException::class);
        $this->expectExceptionMessage('重叠租期');
        $this->app->contracts->activate((int) $draft['id'], $this->actor);
    }

    public function testDeletedRoomCannotActivateDraftContract(): void
    {
        $asset = $this->createAsset(94111, 'D-DELETED');
        $contract = $this->createContract((int) $asset['id'], 'DELETE-DRAFT', TestSchema::date(0), TestSchema::date(10));
        $now = gmdate('Y-m-d H:i:s');
        $statement = $this->pdo->prepare('UPDATE oa_assets SET delete_time = ?, update_time = ? WHERE id = ?');
        $statement->execute([$now, $now, (int) $asset['id']]);

        try {
            $this->app->contracts->activate((int) $contract['id'], $this->actor);
            self::fail('已删除资产不应该能随合同生效');
        } catch (OaException $error) {
            self::assertSame(['有房间资产不存在'], $error->fields['asset_ids'] ?? []);
        }
    }

    public function testApplicationEntryClosesExpiredContractBeforeUse(): void
    {
        $asset = $this->createAsset(94121, 'D-LAZY');
        $contract = $this->createContract((int) $asset['id'], 'LAZY-EXP', TestSchema::date(-20), TestSchema::date(-1));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);

        $this->app->listContracts(['page' => 1, 'page_size' => 20], $this->actor);
        self::assertSame('expired', $this->app->contracts->detail((int) $contract['id'])['contract_status']);
        $released = (int) $this->pdo->query("SELECT COUNT(*) FROM spatial_usage_registry WHERE resource_type = 'oa_contract' AND released_at IS NOT NULL")->fetchColumn();
        self::assertSame(1, $released);
    }

    public function testPartialEarlyTerminateKeepsContractActive(): void
    {
        $first = $this->createAsset(94011, 'D-411');
        $second = $this->createAsset(94012, 'D-412');
        $contract = $this->createContractWithAssets([(int) $first['id'], (int) $second['id']], 'D-PART', TestSchema::date(0), TestSchema::date(60));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);

        $result = $this->app->contracts->earlyTerminate((int) $contract['id'], [(int) $first['id']], '单间提前退租', $this->actor);
        self::assertSame('active', $result['contract_status']);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([94011, 94012]);
        self::assertSame('vacant', $batch[0]['lease_status']);
        self::assertSame('leased', $batch[1]['lease_status']);
    }

    public function testManualOverrideAndRestoreAutomaticAreLogged(): void
    {
        $asset = $this->createAsset(95001, 'E-501');
        $payload = $this->app->leaseStatuses->override((int) $asset['id'], 'maintenance', '电梯检修', $this->actor);
        self::assertSame('maintenance', $payload['lease_status']);
        self::assertSame('vacant', $payload['automatic_status']);

        $restored = $this->app->leaseStatuses->override((int) $asset['id'], null, '检修完成', $this->actor);
        self::assertSame('vacant', $restored['lease_status']);
        $logs = $this->app->leaseStatuses->logs((int) $asset['id']);
        self::assertSame('restore_auto', $logs[0]['action']);
        self::assertSame('manual_override', $logs[1]['action']);
    }

    public function testSpatialRegistryAndBusinessRowsRollbackInSameTransaction(): void
    {
        $this->pdo->beginTransaction();
        $asset = $this->createAsset(96001, 'F-601');
        $contract = $this->createContract((int) $asset['id'], 'F-001', TestSchema::date(0), TestSchema::date(30));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);
        self::assertGreaterThan(0, (int) $this->pdo->query('SELECT COUNT(*) FROM spatial_usage_registry')->fetchColumn());
        $this->pdo->rollBack();

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM oa_assets')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM oa_contracts')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM oa_contract_assets')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM oa_lease_status_logs')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM spatial_usage_registry')->fetchColumn());
    }

    public function testRenewTransitionOnOverdueActiveContractStillWorks(): void
    {
        $asset = $this->createAsset(95521, 'E-LATE');
        $contract = $this->createContract((int) $asset['id'], 'E-LATE-001', TestSchema::date(-20), TestSchema::date(-1));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);

        $renewed = $this->app->transitionContract((string) $contract['id'], 'renew', [
            'contract_no' => 'E-LATE-002',
            'start_date' => TestSchema::date(0),
            'end_date' => TestSchema::date(30),
            'rent_amount' => '3000',
            'deposit_amount' => '3000',
        ], $this->actor);
        self::assertSame('active', $renewed['contract_status']);

        $this->app->listContracts(['page' => 1, 'page_size' => 20], $this->actor);
        self::assertSame('renewed', $this->app->contracts->detail((int) $contract['id'])['contract_status']);
    }

    public function testExpiredOriginalContractBecomesRenewedWhenReplacementExists(): void
    {
        $asset = $this->createAsset(95511, 'E-RENEW');
        $contract = $this->createContract((int) $asset['id'], 'E-RENEW-001', TestSchema::date(-20), TestSchema::date(-1));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);
        $renewed = $this->app->contracts->renew((int) $contract['id'], [
            'contract_no' => 'E-RENEW-002',
            'start_date' => TestSchema::date(0),
            'end_date' => TestSchema::date(30),
            'rent_amount' => '3000',
            'deposit_amount' => '3000',
        ], $this->actor);
        self::assertSame('active', $renewed['contract_status']);

        self::assertSame(1, $this->app->leaseStatuses->closeExpired());
        self::assertSame('renewed', $this->app->contracts->detail((int) $contract['id'])['contract_status']);
    }

    public function testAutoExpireReleasesSpatialContractRowsAndWritesLog(): void
    {
        $asset = $this->createAsset(95501, 'E-EXP');
        $contract = $this->createContract((int) $asset['id'], 'E-EXP-001', TestSchema::date(-20), TestSchema::date(-1));
        $this->app->contracts->activate((int) $contract['id'], $this->actor);

        self::assertSame(1, $this->app->leaseStatuses->closeExpired());
        self::assertSame(0, $this->app->leaseStatuses->closeExpired());
        self::assertSame('expired', $this->app->contracts->detail((int) $contract['id'])['contract_status']);
        $batch = $this->app->leaseStatuses->batchBySpatialNodes([95501]);
        self::assertSame('vacant', $batch[0]['lease_status']);
        $released = (int) $this->pdo->query("SELECT COUNT(*) FROM spatial_usage_registry WHERE resource_type = 'oa_contract' AND released_at IS NOT NULL")->fetchColumn();
        self::assertSame(1, $released);
        $logs = $this->app->leaseStatuses->logs((int) $asset['id']);
        self::assertSame('auto_expire', $logs[0]['action']);
        self::assertSame(1, count(array_filter($logs, static fn(array $row): bool => $row['action'] === 'auto_expire')));
    }

    public function testMigrationDownAndReupgrade(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/migrations/*.down.sql');
        self::assertIsArray($files);
        rsort($files);
        foreach ($files as $file) {
            $sql = (string) file_get_contents($file);
            $sql = (string) preg_replace('/^--[^\n]*(?:\r?\n|$)/m', '', $sql);
            foreach (explode(';', $sql) as $statement) {
                $statement = trim($statement);
                if ($statement !== '') {
                    $this->pdo->exec($statement);
                }
            }
        }
        TestSchema::migrate($this->pdo);
        $asset = $this->createAsset(96901, 'M-901');
        self::assertSame('M-901', $asset['asset_code']);
    }

    public function testSpatialBridgeGracefullyDegradesWhenRegistryTableMissing(): void
    {
        $pdo = TestSchema::pdo(false);
        $app = new OaApplication($pdo);
        $asset = $app->assets->create([
            'asset_code' => 'NO-REGISTRY',
            'asset_name' => '无登记表房间',
            'asset_type' => 'room',
            'spatial_node_id' => '97001',
        ], $this->actor);
        self::assertSame('NO-REGISTRY', $asset['asset_code']);
    }

    public function testPermissionDeniedWithoutPermissionCode(): void
    {
        $ordinary = new OaActor('2', 'viewer', [], false);
        $this->expectException(OaException::class);
        $this->expectExceptionMessage('你没有权限做这个操作');
        $this->app->listAssets([], $ordinary);
    }

    /** @return array<string, mixed> */
    private function createAsset(int $nodeId, string $code, bool $selfUse = false): array
    {
        return $this->app->assets->create([
            'asset_code' => $code,
            'asset_name' => $code . ' 房间',
            'asset_type' => 'room',
            'spatial_node_id' => (string) $nodeId,
            'area' => '30.00',
            'is_self_use' => $selfUse,
        ], $this->actor);
    }

    /** @return array<string, mixed> */
    private function createContract(int $assetId, string $contractNo, string $start, string $end): array
    {
        return $this->createContractWithAssets([$assetId], $contractNo, $start, $end);
    }

    /** @param list<int> $assetIds @return array<string, mixed> */
    private function createContractWithAssets(array $assetIds, string $contractNo, string $start, string $end): array
    {
        return $this->app->contracts->create([
            'contract_no' => $contractNo,
            'tenant_name' => '示例租户',
            'tenant_contact' => '13800000000',
            'start_date' => $start,
            'end_date' => $end,
            'rent_amount' => '3000',
            'deposit_amount' => '3000',
            'asset_ids' => $assetIds,
        ], $this->actor);
    }
}
