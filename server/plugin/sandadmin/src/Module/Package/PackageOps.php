<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseReleaseStore;
use Sandadmin\Infra\Lock\ExecutionGrant;
use Sandadmin\Infra\Lock\LifecycleCoordinator;
use Sandadmin\Infra\Lock\LifecycleRuntime;
use Sandadmin\Infra\Lock\LockUnavailable;
use Sandadmin\Infra\Lock\SingleFlightTicket;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserExportFile;

/**
 * 插件与系统升级的网页入口。只登记元数据和生命周期，不执行上传内容，不 include 任何安装包。
 * 编译制品（生产）一律拒绝。官方目录里的条目也只是名称和版本，没有可执行代码。
 */
final class PackageOps
{
    private const EXECUTOR = 'package-ops';
    private const PACKAGE_FALLBACK_FILE_NAME = '安装包.json';

    /** 收尾前要重跑契约收集的申请种类；system_upgrade 不带插件片段，不参与。 */
    private const PLUGIN_KINDS = ['plugin_install', 'plugin_upgrade', 'plugin_uninstall', 'plugin_upgrade_batch'];

    /** @var list<array{code: string, name: string, version: string, latest_version: string, description: string}> */
    private const CATALOG = [
        [
            'code' => 'flow',
            'name' => '流程审批',
            'version' => '1.0.0',
            'latest_version' => '1.1.0',
            'description' => '同事提交申请后，按设定的步骤审批',
        ],
    ];

    public function __construct(private readonly Connection $connection, ?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 6);
    }

    /** 契约收集扫的仓根（contract/ + server/plugin/ 都从它下面找）。 */
    private readonly string $repoRoot;

    private ?SqlDialect $dialect = null;

    /** @return array{status: int, body: array<string, mixed>} */
    public function overview(string $requestId): array
    {
        return ApiOutcome::ok([
            'compiled' => PackageGate::compiled(),
            'package_ops_enabled' => PackageGate::opsEnabled(),
            'signature_required' => true,
        ], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function market(string $requestId): array
    {
        if (!PackageGate::opsEnabled()) {
            return ApiOutcome::ok(['items' => []], $requestId);
        }

        return ApiOutcome::ok(['items' => $this->marketItems()], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function installed(string $requestId): array
    {
        if (!PackageGate::opsEnabled()) {
            return ApiOutcome::ok(['items' => []], $requestId);
        }
        $items = [];
        foreach ($this->marketItems() as $item) {
            if ($item['installed'] === true) {
                $items[] = $item;
            }
        }

        return ApiOutcome::ok(['items' => $items], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function showPlugin(string $code, string $requestId): array
    {
        foreach ($this->marketItems() as $item) {
            if ($item['code'] === $code) {
                return ApiOutcome::ok($item, $requestId);
            }
        }

        return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function updateStatus(string $requestId): array
    {
        return ApiOutcome::ok($this->statusBody(), $requestId);
    }

    /**
     * 「检查更新」＝离线回环探测 + 状态刷新：探测只打本机回环，
     * 明细如实进 data.probe，checked_time 记本次探测时间。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function updateCheck(string $requestId, ?UpdateProbe $probe = null): array
    {
        $status = $this->statusBody();
        $report = $probe?->run();
        $status['probe'] = $report;
        if ($report !== null) {
            $status['checked_time'] = $report['checked_time'];
        }

        return ApiOutcome::ok($status, $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function install(string $code, OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('plugin_install', $code, 'official', false), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $entry = $this->catalogEntry($code);
        if ($entry === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
        }
        if ($this->installedVersion($code) !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, '「' . $entry['name'] . '」已经装好了', [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_install', $code, 'official', null, $entry['version'], false, null, null, $requestId, $idempotencyKey);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgrade(string $code, OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('plugin_upgrade', $code, 'official', false), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $entry = $this->catalogEntry($code);
        if ($entry === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
        }
        $current = $this->installedVersion($code);
        if ($current === null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, '这个插件还没安装', [], $requestId);
        }
        if ($current === $entry['latest_version']) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE, '不能装比现在更旧的版本', [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_upgrade', $code, 'official', $current, $entry['latest_version'], false, null, null, $requestId, $idempotencyKey);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function uninstall(string $code, bool $deletePluginRow, OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('plugin_uninstall', $code, 'official', $deletePluginRow), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $entry = $this->catalogEntry($code);
        if ($entry === null || $this->installedVersion($code) === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
        }
        $current = $this->installedVersion($code);

        return $this->enqueue($actor, 'plugin_uninstall', $code, 'official', $current, null, $deletePluginRow, null, null, $requestId, $idempotencyKey);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgradeAll(OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('plugin_upgrade_batch', '*', 'official', false), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $items = [];
        foreach ($this->marketItems() as $item) {
            $code = $item['code'] ?? null;
            if ($item['installed'] === true && $item['upgrade_available'] === true && is_string($code) && $code !== '') {
                $items[] = [
                    'code' => $code,
                    'from_version' => $item['version'],
                    'to_version' => $item['latest_version'],
                    'state' => 'queued',
                    'previous_release_id' => $this->currentPluginRelease($this->connection, $code),
                ];
            }
        }
        if ($items === []) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::UPDATE_NOT_AVAILABLE, '现在没有可以升级的插件', [], $requestId);
        }
        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_upgrade_batch', '*', 'official', null, null, false, $encoded, null, $requestId, $idempotencyKey);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upload(string $fileName, string $bytes, OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $payloadFingerprint = self::uploadFingerprint($fileName, hash('sha256', $bytes));
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('plugin_install', '', 'upload', false, $payloadFingerprint), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $blocked = $this->rejectUpload($fileName, $bytes, $requestId);
        if ($blocked !== null) {
            return $blocked;
        }
        $decoded = json_decode($bytes, true);
        $code = is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : '';
        $entry = $this->catalogEntry($code);
        if ($entry === null) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, '这个文件不是能用的安装包，请检查后再试', [], $requestId);
        }
        if ($this->installedVersion($code) !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, '「' . $entry['name'] . '」已经装好了', [], $requestId);
        }
        $fileId = $this->storePackage($fileName, $bytes, $actor->userId);

        return $this->enqueue($actor, 'plugin_install', $code, 'upload', null, $entry['version'], false, null, $fileId, $requestId, $idempotencyKey, $payloadFingerprint);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function startUpdate(OrgActor $actor, string $requestId, ?string $idempotencyKey = null): array
    {
        $denied = $this->guard($actor, $requestId, true);
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->idempotentOutcome($idempotencyKey, self::payloadHash('system_upgrade', 'host', 'official', false), $requestId);
        if ($replayed !== null) {
            return $replayed;
        }
        $status = $this->statusBody();
        if ($status['update_available'] !== true || !is_string($status['latest_version'])) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::UPDATE_NOT_AVAILABLE, '已经是最新版本', [], $requestId);
        }

        return $this->enqueue(
            $actor,
            'system_upgrade',
            'host',
            'official',
            is_string($status['current_version']) ? $status['current_version'] : '1.1.0',
            $status['latest_version'],
            false,
            null,
            null,
            $requestId,
            $idempotencyKey,
        );
    }

    /** 轮询时往前走一阶段；每次状态跃迁都重新领证、绑定 fence，并在租约事务内提交。 */
    public function advance(string $publicId): void
    {
        if (!PackageGate::opsEnabled()) {
            return;
        }
        if (preg_match('/^[0-9a-fA-F-]{36}$/', $publicId) !== 1) {
            return;
        }
        $publicId = strtolower($publicId);
        $row = $this->connection->fetchAssociative(
            'SELECT id, kind, target_code, source, from_version, to_version, purge_data, state, stage_key, progress, items,'
            . ' request_id, request_hash, actor_ref, executor_id, fence_token, package_file_id, previous_release_id'
            . ' FROM sand_system_lifecycle_request WHERE public_id = ?'
            . ' AND state IN (\'queued\', \'running\')',
            [$publicId],
        );
        if ($row === false) {
            return;
        }
        $storedExecutor = is_string($row['executor_id'] ?? null) ? $row['executor_id'] : null;
        if (!$this->ownedByPackageFlow($storedExecutor)) {
            return;
        }
        $kind = is_string($row['kind'] ?? null) ? $row['kind'] : '';
        $target = is_string($row['target_code'] ?? null) ? $row['target_code'] : '';
        $source = is_string($row['source'] ?? null) ? $row['source'] : '';
        $requestKey = is_string($row['request_id'] ?? null) ? $row['request_id'] : '';
        $state = is_string($row['state'] ?? null) ? $row['state'] : '';
        if ($requestKey === '' || $kind === '' || $target === '' || $source === '' || $state === '') {
            return;
        }
        $items = is_string($row['items'] ?? null) ? $row['items'] : null;
        $toVersion = is_string($row['to_version'] ?? null) ? $row['to_version'] : null;
        $purge = $this->booleanValue($row['purge_data'] ?? null);
        $packageFileRaw = $row['package_file_id'] ?? null;
        $packageFileId = (is_int($packageFileRaw) || (is_string($packageFileRaw) && ctype_digit($packageFileRaw))) ? (int) $packageFileRaw : null;
        $payloadFingerprint = null;
        if ($source === 'upload' && $packageFileId !== null && $packageFileId > 0) {
            $fileRow = $this->connection->fetchAssociative('SELECT sha256, original_name FROM sand_system_file WHERE id = ?', [$packageFileId]);
            $storedSha = is_array($fileRow) ? ($fileRow['sha256'] ?? null) : null;
            $storedName = is_array($fileRow) ? ($fileRow['original_name'] ?? null) : null;
            $payloadFingerprint = is_string($storedSha) && $storedSha !== '' && is_string($storedName)
                ? self::uploadFingerprint($storedName, $storedSha)
                : null;
        }
        $hash = is_string($row['request_hash'] ?? null) ? rtrim($row['request_hash']) : '';
        if ($hash === '') {
            $hashTarget = $source === 'upload' ? '' : $target;
            $hash = self::payloadHash($kind, $hashTarget, $source, $purge, $payloadFingerprint);
        }
        $actorRef = is_string($row['actor_ref'] ?? null) && $row['actor_ref'] !== '' ? $row['actor_ref'] : 'legacy';
        $fenceRaw = $row['fence_token'] ?? null;
        $fence = (is_int($fenceRaw) || (is_string($fenceRaw) && ctype_digit($fenceRaw))) ? (int) $fenceRaw : null;
        try {
            $ticket = new SingleFlightTicket(
                $requestKey,
                $hash,
                $source,
                $actorRef,
                false,
                $kind,
                $target,
                $state,
                $storedExecutor,
                $fence,
            );
        } catch (\InvalidArgumentException) {
            return;
        }

        $executorName = self::EXECUTOR . ':' . gethostname() . ':' . getmypid();
        $coordinator = LifecycleRuntime::coordinator($this->connection, $executorName);
        $repair = static function (DatabaseLease $lease, Connection $transaction) use ($requestKey, $hash, $actorRef): void {
            $transaction->executeStatement(
                'UPDATE sand_system_lifecycle_request SET'
                . ' request_hash = CASE WHEN request_hash IS NULL OR TRIM(request_hash) = \'\' THEN :request_hash ELSE request_hash END,'
                . ' actor_type = CASE WHEN actor_type IS NULL OR actor_type = \'\' THEN \'user\' ELSE actor_type END,'
                . ' actor_ref = CASE WHEN actor_ref IS NULL OR actor_ref = \'\' THEN :actor_ref ELSE actor_ref END'
                . ' WHERE request_id = :request_id',
                ['request_hash' => $hash, 'actor_ref' => $actorRef, 'request_id' => $requestKey],
            );
        };
        try {
            $grant = $coordinator->resume($ticket, $repair);
        } catch (LockUnavailable) {
            return;
        }

        $next = $this->nextStep($kind, is_string($row['stage_key'] ?? null) ? $row['stage_key'] : null, OrgSql::int($row['progress'] ?? 0));
        if (!$next['done']) {
            try {
                $coordinator->runGuardedTransaction(
                    $grant,
                    function (Connection $transaction) use ($row, $next, $grant): void {
                        $this->writeProgressStep($transaction, OrgSql::int($row['id'] ?? 0), $grant->fenceToken(), $next);
                    },
                );
                $coordinator->abort($grant);
            } catch (\Throwable $error) {
                $this->abortQuietly($coordinator, $grant);
                error_log('生命周期阶段推进失败 ' . $error::class . ': ' . $error->getMessage());
            }

            return;
        }

        $failure = $this->contractFailure($kind);
        try {
            if ($failure !== null) {
                $coordinator->complete(
                    $grant,
                    'failed',
                    function (Connection $transaction) use ($row, $grant, $failure): void {
                        $this->writeFailureDetails(
                            $transaction,
                            OrgSql::int($row['id'] ?? 0),
                            $grant->fenceToken(),
                            $failure['stage'],
                            $failure['error_code'],
                            $failure['message'],
                        );
                    },
                );

                return;
            }
            $coordinator->complete(
                $grant,
                'succeeded',
                function (Connection $transaction) use ($row, $next, $grant): void {
                    $this->apply($row, $transaction, $grant->fenceToken());
                    $this->writeSuccessDetails($transaction, OrgSql::int($row['id'] ?? 0), $grant->fenceToken(), $next['stage_key']);
                },
            );
        } catch (\Throwable $error) {
            // 终态事务整体回滚后，立即按持久申请重新领证并补写 failed；补写也走同一租约门禁。
            error_log('生命周期终态提交失败 ' . $error::class . ': ' . $error->getMessage());
            $this->markTerminalFailure($coordinator, $ticket, $repair, OrgSql::int($row['id'] ?? 0), $error);
        }
    }

    /** @param callable(DatabaseLease, Connection): void $repair */
    private function markTerminalFailure(
        LifecycleCoordinator $coordinator,
        SingleFlightTicket $ticket,
        callable $repair,
        int $requestDbId,
        \Throwable $cause,
    ): void {
        try {
            $errorCode = $cause instanceof LockUnavailable && $cause->reason() === 'release_conflict'
                ? ErrorCodeRegistry::STALE_VERSION
                : ErrorCodeRegistry::INTERNAL_ERROR;
            $grant = $coordinator->resume($ticket, $repair);
            $coordinator->complete(
                $grant,
                'failed',
                function (Connection $transaction) use ($requestDbId, $grant, $errorCode): void {
                    $this->writeFailureDetails(
                        $transaction,
                        $requestDbId,
                        $grant->fenceToken(),
                        ErrorText::forCode($errorCode),
                        $errorCode,
                        ErrorText::forCode($errorCode),
                    );
                },
            );
        } catch (\Throwable $failure) {
            error_log('生命周期失败终态补写失败 ' . $failure::class . ': ' . $failure->getMessage());
        }
    }

    /** @param array{done: bool, stage: string, stage_key: string|null, progress: int} $next */
    private function writeProgressStep(Connection $transaction, int $requestDbId, int $fenceToken, array $next): void
    {
        $affectedRows = $transaction->executeStatement(
            'UPDATE sand_system_lifecycle_request SET state = \'running\', stage = :stage, stage_key = :stage_key,'
            . ' progress = :progress, start_time = COALESCE(start_time, CURRENT_TIMESTAMP), heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND fence_token = :fence_token AND state IN (\'queued\', \'running\')',
            [
                'stage' => $next['stage'],
                'stage_key' => $next['stage_key'],
                'progress' => $next['progress'],
                'id' => $requestDbId,
                'fence_token' => $fenceToken,
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('fence_mismatch', 'lifecycle progress write fence mismatch; transaction rolled back');
        }
    }

    private function writeSuccessDetails(Connection $transaction, int $requestDbId, int $fenceToken, ?string $stageKey): void
    {
        $affectedRows = $transaction->executeStatement(
            'UPDATE sand_system_lifecycle_request SET stage = :stage, stage_key = :stage_key, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND fence_token = :fence_token AND state = \'running\'',
            ['stage' => '已完成', 'stage_key' => $stageKey, 'id' => $requestDbId, 'fence_token' => $fenceToken],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('fence_mismatch', 'lifecycle success detail fence mismatch; transaction rolled back');
        }
    }

    private function writeFailureDetails(
        Connection $transaction,
        int $requestDbId,
        int $fenceToken,
        string $stage,
        string $errorCode,
        string $message,
    ): void {
        $affectedRows = $transaction->executeStatement(
            'UPDATE sand_system_lifecycle_request SET rolled_back = true, stage = :stage,'
            . ' error_code = :error_code, error_message = :error_message, heartbeat_time = CURRENT_TIMESTAMP'
            . ' WHERE id = :id AND fence_token = :fence_token AND state = \'running\'',
            [
                'stage' => $stage,
                'error_code' => $errorCode,
                'error_message' => mb_substr($message, 0, 480),
                'id' => $requestDbId,
                'fence_token' => $fenceToken,
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('fence_mismatch', 'lifecycle failure detail fence mismatch; transaction rolled back');
        }
    }

    /** @return array{stage: string, error_code: string, message: string}|null */
    private function contractFailure(string $kind): ?array
    {
        if (!in_array($kind, self::PLUGIN_KINDS, true)) {
            return null;
        }
        try {
            $report = ContractBuild::collectPlugins($this->repoRoot);
        } catch (\Throwable $error) {
            error_log('契约收集失败 ' . $error::class . ': ' . $error->getMessage());

            return [
                'stage' => '契约收集异常',
                'error_code' => ErrorCodeRegistry::INTERNAL_ERROR,
                'message' => '契约收集异常：' . $error->getMessage(),
            ];
        }
        if ($report['result'] === 'ok') {
            return null;
        }
        $reasons = array_merge($report['problems'], $report['conflicts']);
        if ($reasons === []) {
            $reasons = $report['warnings'];
        }

        return [
            'stage' => '契约冲突',
            'error_code' => ErrorCodeRegistry::PLUGIN_CONTRACT_CONFLICT,
            'message' => '插件契约与现有声明冲突：' . implode('；', $reasons),
        ];
    }

    private function ownedByPackageFlow(?string $executorId): bool
    {
        return $executorId === null
            || $executorId === ''
            || $executorId === self::EXECUTOR
            || (strlen($executorId) === 32 && ctype_xdigit($executorId));
    }

    private function abortQuietly(LifecycleCoordinator $coordinator, ExecutionGrant $grant): void
    {
        try {
            $coordinator->abort($grant);
        } catch (\Throwable $error) {
            error_log('生命周期租约释放失败 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function guard(OrgActor $actor, string $requestId, bool $update): ?array
    {
        if ($actor->userId <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, '请先登录', [], $requestId);
        }
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, '只有超级管理员能安装和升级', [], $requestId);
        }
        if (PackageGate::compiled() || !PackageGate::opsEnabled()) {
            $message = $update ? PackageGate::UPDATE_COMPILED_MESSAGE : PackageGate::COMPILED_MESSAGE;

            return ApiOutcome::fail(403, $update ? ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN : ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, $message, [], $requestId);
        }
        return null;
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function rejectUpload(string $fileName, string $bytes, string $requestId): ?array
    {
        $lower = strtolower($fileName);
        $compiledName = str_ends_with($lower, '.phar') || str_ends_with($lower, '.so');
        $decoded = json_decode($bytes, true);
        $compiledFlag = is_array($decoded) && ($decoded['compiled'] ?? false) === true;
        if ($compiledName || $compiledFlag || str_contains(substr($bytes, 0, 512), "\0")) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, PackageGate::COMPILED_PLUGIN_MESSAGE, [], $requestId);
        }
        if (!is_array($decoded)) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, '这个文件不是能用的安装包，请检查后再试', [], $requestId);
        }

        return null;
    }

    private function resolveDialect(): SqlDialect
    {
        if ($this->dialect === null) {
            $this->dialect = SqlDialect::fromConnection($this->connection);
        }

        return $this->dialect;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function enqueue(
        OrgActor $actor,
        string $kind,
        string $target,
        string $source,
        ?string $fromVersion,
        ?string $toVersion,
        bool $deletePluginRow,
        ?string $items,
        ?int $packageFileId,
        string $requestId,
        ?string $idempotencyKey = null,
        ?string $payloadFingerprint = null,
    ): array {
        $clientKey = self::clientRequestKey($idempotencyKey);
        $hashTarget = $source === 'upload' ? '' : $target;
        $requestHash = self::payloadHash($kind, $hashTarget, $source, $deletePluginRow, $payloadFingerprint);
        $previousReleaseId = in_array($kind, ['plugin_install', 'plugin_upgrade', 'plugin_uninstall'], true)
            ? $this->currentPluginRelease($this->connection, $target)
            : null;
        try {
            LifecycleRuntime::flightGate($this->connection)->claim(
                $clientKey,
                $requestHash,
                $source,
                'user:' . $actor->userId,
                $kind,
                $target,
                $packageFileId,
                [
                    'from_version' => $fromVersion,
                    'to_version' => $toVersion,
                    'purge_data' => $deletePluginRow,
                    'items' => $items,
                    'previous_release_id' => $previousReleaseId,
                    'requested_by' => $actor->userId,
                    'executor_id' => null,
                ],
            );
        } catch (LockUnavailable $error) {
            if ($error->reason() === 'idempotency_conflict') {
                return ApiOutcome::fail(409, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED), [], $requestId);
            }

            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BUSY, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BUSY), [], $requestId);
        }

        $row = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id, state'
            . ' FROM sand_system_lifecycle_request WHERE request_id = ?',
            [$clientKey],
        );
        if (!is_array($row) || !is_string($row['public_id'] ?? null)) {
            return ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }

        return ApiOutcome::ok([
            'request_id' => $row['public_id'],
            'state' => is_string($row['state'] ?? null) ? $row['state'] : 'queued',
        ], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function idempotentOutcome(?string $idempotencyKey, string $requestHash, string $requestId): ?array
    {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            return null;
        }
        $clientKey = self::clientRequestKey($idempotencyKey);
        $row = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id, state, request_hash'
            . ' FROM sand_system_lifecycle_request WHERE request_id = ?',
            [$clientKey],
        );
        if (!is_array($row)) {
            return null;
        }
        $storedHash = is_string($row['request_hash'] ?? null) ? rtrim($row['request_hash']) : '';
        if ($storedHash === '' || !hash_equals($storedHash, $requestHash)) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED), [], $requestId);
        }

        return ApiOutcome::ok([
            'request_id' => is_string($row['public_id'] ?? null) ? $row['public_id'] : '',
            'state' => is_string($row['state'] ?? null) ? $row['state'] : 'queued',
        ], $requestId);
    }

    private static function clientRequestKey(?string $idempotencyKey): string
    {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            return 'pkg_' . bin2hex(random_bytes(16));
        }
        $key = trim($idempotencyKey);
        if (strlen($key) <= 64 && preg_match('/^[A-Za-z0-9._:-]+$/', $key) === 1) {
            return $key;
        }

        return 'pkg_' . substr(hash('sha256', $key), 0, 32);
    }

    private static function uploadFingerprint(string $fileName, string $bytesSha256): string
    {
        $safeName = $fileName === '' ? self::PACKAGE_FALLBACK_FILE_NAME : $fileName;
        $storedName = mb_substr($safeName, 0, 255);

        return hash('sha256', hash('sha256', $storedName) . ':' . $bytesSha256);
    }

    private static function payloadHash(
        string $kind,
        string $target,
        string $source,
        bool $deletePluginRow,
        ?string $payloadFingerprint = null,
    ): string {
        $encoded = json_encode([
            'kind' => $kind,
            'target_code' => $target,
            'source' => $source,
            'purge_data' => $deletePluginRow,
            'package_fingerprint' => $payloadFingerprint,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('lifecycle payload hash encoding failed');
        }

        return hash('sha256', $encoded);
    }

    private function booleanValue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === 't' || $value === '1';
    }

    /** 只把上传字节存成安装包文件，不解析成可执行代码；同一人重传同字节直接复用原文件行。 */
    private function storePackage(string $fileName, string $bytes, int $uploaderId): int
    {
        $sha256 = hash('sha256', $bytes);
        $existing = $this->connection->fetchOne(
            'SELECT id FROM sand_system_file WHERE sha256 = :sha256 AND purpose = \'package\' AND uploader_id = :uploader_id ORDER BY id LIMIT 1',
            ['sha256' => $sha256, 'uploader_id' => $uploaderId],
        );
        if ((is_int($existing) || (is_string($existing) && ctype_digit($existing))) && (int) $existing > 0) {
            return (int) $existing;
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('无法准备安装包文件');
        }
        $written = fwrite($stream, $bytes);
        if ($written === false) {
            fclose($stream);
            throw new \RuntimeException('无法准备安装包文件');
        }
        $storage = LocalFileStorage::open(UserExportFile::root());
        $key = $storage->writeStream($stream);
        fclose($stream);
        $safeName = $fileName === '' ? self::PACKAGE_FALLBACK_FILE_NAME : $fileName;
        $dialect = $this->resolveDialect();
        $params = [
            'original_name' => mb_substr($safeName, 0, 255),
            'size_bytes' => strlen($bytes),
            'sha256' => $sha256,
            'storage_key' => $key,
            'uploader_id' => $uploaderId,
        ];
        $idColumn = '';
        $idValue = '';
        $idPolicy = LegacyIdPolicy::current();
        if ($idPolicy->useExplicitId(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Module\\Package\\PackageOps::storePackage', $dialect->isMysql())) {
            $params['id'] = $idPolicy->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Module\\Package\\PackageOps::storePackage', $dialect->isMysql());
            $idColumn = 'id, ';
            $idValue = ':id, ';
        }
        $inserted = $dialect->insertAndReturn(
            $this->connection,
            'INSERT INTO sand_system_file ('
            . ' ' . $idColumn . 'original_name, kind, media_type, extension, size_bytes, sha256,'
            . ' storage_key, visibility, purpose, usage_tracked, uploader_id'
            . ' ) VALUES ('
            . ' ' . $idValue . ':original_name, \'other\', \'application/json\', \'json\', :size_bytes, :sha256,'
            . ' :storage_key, \'private\', \'package\', false, :uploader_id'
            . ' )',
            $params,
            'sand_system_file',
            ['id'],
        );

        return OrgSql::int($inserted['id'] ?? null);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function apply(array $row, Connection $transaction, int $fenceToken): void
    {
        $kind = is_string($row['kind'] ?? null) ? $row['kind'] : '';
        $code = is_string($row['target_code'] ?? null) ? $row['target_code'] : '';
        if ($kind === 'system_upgrade') {
            $version = is_string($row['to_version'] ?? null) ? $row['to_version'] : '1.2.0';
            $encoded = json_encode($version, JSON_UNESCAPED_UNICODE);
            $dialect = $this->resolveDialect();
            $transaction->executeStatement(
                'INSERT INTO sand_system_setting (' . $dialect->identifier('key') . ', ' . $dialect->identifier('value') . ', group_code)'
                . ' VALUES (\'host.version\', ' . $dialect->jsonParameter(':value') . ', \'basic\') '
                . $dialect->upsertClause(['key'], ['value' => null, 'update_time' => 'CURRENT_TIMESTAMP']),
                ['value' => is_string($encoded) ? $encoded : '"1.2.0"'],
            );

            return;
        }
        if ($kind === 'plugin_uninstall') {
            self::assertRequestedVersion($transaction, $kind, $code, $row['from_version'] ?? null);
            $purge = $this->booleanValue($row['purge_data'] ?? null);
            if (!$purge) {
                (new DbalPluginRegistry($transaction))->recordUninstall($code, false);
            }
            $this->retirePluginRelease($transaction, $code, self::requestedPreviousRelease($row), $fenceToken);
            if ($purge) {
                $transaction->executeStatement('DELETE FROM sand_system_plugin WHERE code = ?', [$code]);
            }

            return;
        }
        if ($kind === 'plugin_upgrade_batch') {
            foreach (self::batchItemSnapshots($row['items'] ?? null) as $itemCode => $item) {
                $entry = $this->catalogEntry($itemCode);
                if ($entry === null || $item['to_version'] !== $entry['latest_version']) {
                    throw new LockUnavailable('release_conflict', 'batch item target is no longer supported: ' . $itemCode);
                }
                self::assertRequestedVersion($transaction, $kind, $itemCode, $item['from_version']);
                $this->recordVersion($transaction, $itemCode, $entry['name'], $item['to_version']);
                $this->switchPluginRelease(
                    $transaction,
                    $itemCode,
                    $item['previous_release_id'],
                    self::releaseId($itemCode, $item['to_version']),
                    $fenceToken,
                );
            }

            return;
        }
        $entry = $this->catalogEntry($code);
        if ($entry === null) {
            return;
        }
        $version = is_string($row['to_version'] ?? null) ? $row['to_version'] : $entry['version'];
        self::assertRequestedVersion($transaction, $kind, $code, $row['from_version'] ?? null);
        $this->recordVersion($transaction, $code, $entry['name'], $version);
        $this->switchPluginRelease(
            $transaction,
            $code,
            self::requestedPreviousRelease($row),
            self::releaseId($code, $version),
            $fenceToken,
        );
    }

    /** 启停口径只在账本里定一份：首装与重装停在 disabled，升级不改启停。 */
    private function recordVersion(Connection $transaction, string $code, string $name, string $version): void
    {
        (new DbalPluginRegistry($transaction))
            ->recordInstall($code, $name, $version, hash('sha256', $code . '-' . $version));
    }

    private static function releaseId(string $code, string $version): string
    {
        return 'rel_' . substr(hash('sha256', $code . '@' . $version), 0, 32);
    }

    /**
     * 批量申请逐项冻结的版本与发布指针；快照缺失或形状损坏时 fail-closed。
     *
     * @return array<string, array{from_version: string, to_version: string, previous_release_id: string|null}>
     */
    private static function batchItemSnapshots(mixed $itemsValue): array
    {
        if (!is_string($itemsValue) || $itemsValue === '') {
            throw new LockUnavailable('grant_unknown', 'batch items release snapshot missing');
        }
        $decoded = json_decode($itemsValue, true);
        if (!is_array($decoded) || $decoded === []) {
            throw new LockUnavailable('grant_unknown', 'batch items release snapshot unreadable');
        }
        $items = [];
        foreach ($decoded as $item) {
            if (!is_array($item) || !is_string($item['code'] ?? null) || !array_key_exists('previous_release_id', $item)) {
                throw new LockUnavailable('grant_unknown', 'batch items release snapshot shape incomplete');
            }
            $code = $item['code'];
            $fromVersion = $item['from_version'] ?? null;
            $toVersion = $item['to_version'] ?? null;
            $release = $item['previous_release_id'];
            if (!is_string($fromVersion) || $fromVersion === '' || !is_string($toVersion) || $toVersion === ''
                || ($release !== null && !is_string($release)) || array_key_exists($code, $items)) {
                throw new LockUnavailable('grant_unknown', 'batch items release snapshot type invalid');
            }
            $items[$code] = [
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
                'previous_release_id' => is_string($release) && $release !== '' ? $release : null,
            ];
        }

        return $items;
    }

    /** 版本快照也必须停在登记那一刻；否则发布后移的指针会把过期卸载误认为新鲜请求。 */
    private static function assertRequestedVersion(Connection $transaction, string $kind, string $code, mixed $fromVersion): void
    {
        if ($fromVersion !== null && !is_string($fromVersion)) {
            throw new LockUnavailable('grant_unknown', 'lifecycle version snapshot type invalid');
        }
        $expected = is_string($fromVersion) && $fromVersion !== '' ? $fromVersion : null;
        if ($kind === 'plugin_install' && $expected !== null) {
            throw new LockUnavailable('grant_unknown', 'install version snapshot must be empty');
        }
        if (($kind === 'plugin_upgrade' || $kind === 'plugin_uninstall') && $expected === null) {
            throw new LockUnavailable('grant_unknown', 'plugin version snapshot missing');
        }
        if (self::lockedInstalledVersion($transaction, $code) !== $expected) {
            throw new LockUnavailable('release_conflict', 'plugin version changed after the request was queued');
        }
    }

    /**
     * 申请登记时冻结的发布指针；缺快照就按空指针核验，过期请求 fail-closed。
     *
     * @param array<string, mixed> $row
     */
    private static function requestedPreviousRelease(array $row): ?string
    {
        $release = $row['previous_release_id'] ?? null;

        return is_string($release) && $release !== '' ? $release : null;
    }

    private function currentPluginRelease(Connection $connection, string $code): ?string
    {
        $active = $connection->fetchOne('SELECT active_release_id FROM sand_system_plugin WHERE code = ?', [$code]);

        return is_string($active) && $active !== '' ? $active : null;
    }

    private function switchPluginRelease(
        Connection $transaction,
        string $code,
        ?string $expectedReleaseId,
        string $targetReleaseId,
        int $fenceToken,
    ): void {
        (new DatabaseReleaseStore($transaction, $code))->compareAndSwitch(
            self::EXECUTOR,
            $this->repoRoot . '/server/plugin/' . $code,
            $expectedReleaseId,
            $targetReleaseId,
            $fenceToken,
            $transaction,
        );
    }

    private function retirePluginRelease(Connection $transaction, string $code, ?string $expectedReleaseId, int $fenceToken): void
    {
        $affectedRows = $transaction->executeStatement(
            'UPDATE sand_system_plugin SET active_release_id = NULL, pending_release_id = NULL,'
            . ' state_version = state_version + 1, update_time = CURRENT_TIMESTAMP'
            . ' WHERE code = :target_code'
            . ' AND COALESCE(active_release_id, \'\') = COALESCE(:expected_release_id, \'\')'
            . ' AND :fence_token = COALESCE((SELECT MAX(fence_token) FROM sand_system_lifecycle_request), 0)',
            [
                'target_code' => $code,
                'expected_release_id' => $expectedReleaseId,
                'fence_token' => $fenceToken,
            ],
            [
                'target_code' => ParameterType::STRING,
                'expected_release_id' => ParameterType::STRING,
                'fence_token' => ParameterType::INTEGER,
            ],
        );
        if ($affectedRows !== 1) {
            throw new LockUnavailable('release_conflict', 'release retire conditional update missed; transaction rolled back');
        }
    }

    /** @return array{done: bool, stage: string, stage_key: string|null, progress: int} */
    private function nextStep(string $kind, ?string $stageKey, int $progress): array
    {
        if ($kind === 'system_upgrade') {
            $order = [
                null => ['done' => false, 'stage' => '正在检查环境', 'stage_key' => 'check', 'progress' => 20],
                'check' => ['done' => false, 'stage' => '正在备份数据', 'stage_key' => 'backup', 'progress' => 40],
                'backup' => ['done' => false, 'stage' => '正在下载新版本', 'stage_key' => 'download', 'progress' => 60],
                'download' => ['done' => false, 'stage' => '正在切换到新版本', 'stage_key' => 'switch', 'progress' => 80],
                'switch' => ['done' => false, 'stage' => '正在确认能正常用', 'stage_key' => 'verify', 'progress' => 100],
                'verify' => ['done' => true, 'stage' => '已完成', 'stage_key' => 'verify', 'progress' => 100],
            ];

            return $order[$stageKey] ?? $order['verify'];
        }
        if ($progress < 30) {
            return ['done' => false, 'stage' => '正在下载', 'stage_key' => null, 'progress' => 30];
        }
        if ($progress < 60) {
            return ['done' => false, 'stage' => '正在安装', 'stage_key' => null, 'progress' => 60];
        }
        if ($progress < 90) {
            return ['done' => false, 'stage' => '正在检查', 'stage_key' => null, 'progress' => 90];
        }

        return ['done' => true, 'stage' => '已完成', 'stage_key' => null, 'progress' => 100];
    }

    /** @return list<array<string, mixed>> */
    private function marketItems(): array
    {
        $items = [];
        foreach (self::CATALOG as $entry) {
            $installedVersion = $this->installedVersion($entry['code']);
            $installed = $installedVersion !== null;
            $version = $installedVersion ?? $entry['version'];
            $items[] = [
                'id' => $entry['code'],
                'code' => $entry['code'],
                'name' => $entry['name'],
                'version' => $version,
                'state' => $installed ? 'installed' : 'uninstalled',
                'task_state' => $this->taskState($entry['code']),
                'rolled_back' => false,
                // 未接真验签，一律如实 false：目录条目只做了 sha256 完整性校验
                'signature_verified' => false,
                'description' => $entry['description'],
                'provides' => [
                    'menus' => [
                        ['title' => $entry['name'], 'url' => '/plugin/' . $entry['code']],
                    ],
                ],
                'install_time' => null,
                'latest_version' => $entry['latest_version'],
                'installed' => $installed,
                'upgrade_available' => $installed && $version !== $entry['latest_version'],
            ];
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function statusBody(): array
    {
        $current = '1.1.0';
        $stored = $this->connection->fetchOne(
            'SELECT value FROM sand_system_setting WHERE ' . $this->resolveDialect()->identifier('key') . ' = ?',
            ['host.version'],
        );
        if (is_string($stored) && $stored !== '') {
            $decoded = json_decode($stored, true);
            if (is_string($decoded) && $decoded !== '') {
                $current = $decoded;
            }
        }
        $ops = PackageGate::opsEnabled();
        $latest = $ops && $current !== '1.2.0' ? '1.2.0' : null;
        $running = $this->runningUpdate();

        return [
            'current_version' => $current,
            'latest_version' => $latest,
            'update_available' => $latest !== null,
            'changes' => $latest === null ? [] : ['人员、公告和选项的提示更清楚了', '系统升级会按五个步骤显示进度'],
            'bundled_plugins' => [],
            'checked_time' => null,
            'compiled' => PackageGate::compiled(),
            'package_ops_enabled' => $ops,
            'running_request' => $running,
            'last_failed_request' => $running === null ? $this->latestFailedUpdate() : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function latestFailedUpdate(): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id, kind, target_code, source, from_version, to_version, purge_data,'
            . ' state, stage, stage_key, progress, rolled_back, error_code, error_message, create_time, start_time, finish_time'
            . ' FROM sand_system_lifecycle_request WHERE kind = \'system_upgrade\' AND state = \'failed\''
            . ' ORDER BY id DESC LIMIT 1',
        );
        if ($row === false) {
            return null;
        }

        return $this->requestBody($row);
    }

    /** @return array<string, mixed>|null */
    private function runningUpdate(): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id, kind, target_code, source, from_version, to_version, purge_data,'
            . ' state, stage, stage_key, progress, rolled_back, error_code, error_message, create_time, start_time, finish_time'
            . ' FROM sand_system_lifecycle_request WHERE kind = \'system_upgrade\' AND state IN (\'queued\', \'running\')'
            . ' ORDER BY id DESC LIMIT 1',
        );
        if ($row === false) {
            return null;
        }

        return $this->requestBody($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function requestBody(array $row): array
    {
        return [
            'id' => $row['public_id'],
            'kind' => $row['kind'],
            'target_code' => $row['target_code'],
            'source' => $row['source'],
            'from_version' => $row['from_version'],
            'to_version' => $row['to_version'],
            'purge_data' => ($row['purge_data'] ?? null) === true || ($row['purge_data'] ?? null) === 1
                || ($row['purge_data'] ?? null) === 't' || ($row['purge_data'] ?? null) === '1',
            'items' => null,
            'state' => $row['state'],
            'stage' => $row['stage'],
            'stage_key' => $row['stage_key'],
            'progress' => OrgSql::int($row['progress'] ?? 0),
            'rolled_back' => ($row['rolled_back'] ?? null) === true || ($row['rolled_back'] ?? null) === 1
                || ($row['rolled_back'] ?? null) === 't' || ($row['rolled_back'] ?? null) === '1',
            'error_code' => $row['error_code'],
            'error_message' => $row['error_message'],
            'create_time' => is_string($row['create_time'] ?? null) ? $row['create_time'] : '',
            'start_time' => $row['start_time'],
            'finish_time' => $row['finish_time'],
        ];
    }

    private function taskState(string $code): ?string
    {
        $state = $this->connection->fetchOne(
            'SELECT state FROM sand_system_lifecycle_request WHERE target_code = ? AND state IN (\'queued\', \'running\') ORDER BY id DESC LIMIT 1',
            [$code],
        );

        return is_string($state) ? $state : null;
    }

    private function installedVersion(string $code): ?string
    {
        return self::installedVersionOn($this->connection, $code);
    }

    /** 终态核验先锁住插件账本行；否则校验后到写入前仍可能被共享账本插队。 */
    private static function lockedInstalledVersion(Connection $transaction, string $code): ?string
    {
        $sql = 'SELECT version, state FROM sand_system_plugin WHERE code = ?';
        $platform = $transaction->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        $row = $transaction->fetchAssociative($sql, [$code]);
        if (!is_array($row) || ($row['state'] ?? null) === 'uninstalled') {
            return null;
        }

        return is_string($row['version'] ?? null) ? $row['version'] : null;
    }

    private static function installedVersionOn(Connection $connection, string $code): ?string
    {
        $version = $connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state <> \'uninstalled\'',
            [$code],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array{code: string, name: string, version: string, latest_version: string, description: string}|null */
    private function catalogEntry(string $code): ?array
    {
        foreach (self::CATALOG as $entry) {
            if ($entry['code'] === $code) {
                return $entry;
            }
        }

        return null;
    }
}
