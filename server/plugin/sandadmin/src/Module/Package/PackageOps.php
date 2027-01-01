<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\File\LocalFileStorage;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Module\Auth\SudoService;
use Sandadmin\Module\Lifecycle\DatabaseSudoStore;
use Sandadmin\Module\Lifecycle\DatabaseSudoVerifier;
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService as LifecycleSudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserExportFile;

/**
 * 插件与系统升级的网页入口。只登记元数据和生命周期，不执行上传内容，不 include 任何安装包。
 * 编译制品（生产）一律拒绝。官方目录里的条目也只是名称和版本，没有可执行代码。
 */
final class PackageOps
{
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

    /**
     * 网页能受理并由唯一执行器跑到终态的申请类型。网页拿不到执行器要求的安装包，
     * 批量升级与系统升级也没有执行器，一律在入队前拒绝，避免占住全局队列。
     */
    private const WEB_EXECUTABLE_KINDS = ['plugin_uninstall'];

    private readonly LifecycleAuthorization $authorization;

    /**
     * @param list<string>|null $trustedCidrs
     */
    public function __construct(
        private readonly Connection $connection,
        ?LifecycleAuthorization $authorization = null,
        private readonly ?LifecycleSudoService $sudoService = null,
        private readonly ?array $trustedCidrs = null,
    ) {
        $this->authorization = $authorization ?? new SessionLifecycleAuthorization($connection);
    }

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
    public function install(string $code, OrgActor $actor, string $requestId): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $entry = $this->catalogEntry($code);
        if ($entry === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
        }
        if ($this->installedVersion($code) !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, '「' . $entry['name'] . '」已经装好了', [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_install', $code, 'official', null, $entry['version'], false, null, null, $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgrade(string $code, OrgActor $actor, string $requestId): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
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

        return $this->enqueue($actor, 'plugin_upgrade', $code, 'official', $current, $entry['latest_version'], false, null, null, $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function uninstall(string $code, bool $deletePluginRow, OrgActor $actor, string $requestId, ?PackageWriteProof $proof = null): array
    {
        $denied = $this->guard($actor, $requestId, false, $proof === null, $proof === null);
        if ($denied !== null) {
            return $denied;
        }
        if ($proof !== null) {
            $denied = $this->checkProof($proof, $requestId);
            if ($denied !== null) {
                return $denied;
            }
            // 回包丢失后的重试要先于占用、目录与凭据检查：原申请可能仍在排队、已卸载完，凭据也已消费。
            $replayed = $this->replay($proof, self::semanticHash($actor, 'plugin_uninstall', $code, 'official', null, $deletePluginRow, null, null, null, $proof), $requestId);
            if ($replayed !== null) {
                return $replayed;
            }
            $busy = $this->rejectBusy($requestId);
            if ($busy !== null) {
                return $busy;
            }
        }
        $entry = $this->catalogEntry($code);
        $installed = $entry === null ? null : $this->installedRow($code);
        if ($installed === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_uninstall', $code, 'official', $installed['version'], null, $deletePluginRow, null, null, $requestId, null, $proof, $installed['state_version']);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgradeAll(OrgActor $actor, string $requestId): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
        }
        $items = [];
        foreach ($this->marketItems() as $item) {
            if ($item['installed'] === true && $item['upgrade_available'] === true) {
                $items[] = [
                    'code' => $item['code'],
                    'from_version' => $item['version'],
                    'to_version' => $item['latest_version'],
                    'state' => 'queued',
                ];
            }
        }
        if ($items === []) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::UPDATE_NOT_AVAILABLE, '现在没有可以升级的插件', [], $requestId);
        }
        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            return ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, '系统出了点问题，请稍后再试', [], $requestId);
        }

        return $this->enqueue($actor, 'plugin_upgrade_batch', '*', 'official', null, null, false, $encoded, null, $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upload(string $fileName, string $bytes, OrgActor $actor, string $requestId): array
    {
        $denied = $this->guard($actor, $requestId, false);
        if ($denied !== null) {
            return $denied;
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
        $unsupported = $this->rejectUnexecutable('plugin_install', $requestId);
        if ($unsupported !== null) {
            return $unsupported;
        }
        $fileId = $this->storePackage($fileName, $bytes, $actor->userId);

        return $this->enqueue($actor, 'plugin_install', $code, 'upload', null, $entry['version'], false, null, $fileId, $requestId, hash('sha256', $bytes));
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function startUpdate(OrgActor $actor, string $requestId): array
    {
        $denied = $this->guard($actor, $requestId, true);
        if ($denied !== null) {
            return $denied;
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
        );
    }

    /** 网页进程只登记与查询；统一申请只由独立唯一执行器认领，绝不按轮询假推进。 */
    public function advance(string $publicId): void
    {
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function guard(OrgActor $actor, string $requestId, bool $update, bool $sessionSudo = true, bool $singleFlight = true): ?array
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
        $busy = $singleFlight ? $this->rejectBusy($requestId) : null;
        if ($busy !== null) {
            return $busy;
        }
        if ($sessionSudo) {
            try {
                (new SudoService($this->connection, new OrgAudit($this->connection)))->assertActive($actor);
            } catch (OrgException $error) {
                if ($error->errorCode === ErrorCodeRegistry::SUDO_REQUIRED) {
                    try {
                        (new OrgAudit($this->connection))->record(
                            $actor,
                            'security',
                            'sudo-required',
                            ErrorText::detail('audit_sudo_denied'),
                            $update ? 'system' : 'plugin',
                            $update ? 'host' : 'package',
                            ErrorText::detail($update ? 'audit_system_update_label' : 'audit_plugin_operation_label'),
                            $requestId,
                            null,
                            null,
                            ['result' => 'denied', 'code' => $error->errorCode],
                            false,
                        );
                    } catch (\Throwable $auditError) {
                        error_log('高危操作 sudo 拒绝审计失败 ' . $auditError::class . ': ' . $auditError->getMessage());
                    }
                }

                return ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId);
            }
        }

        return null;
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function rejectBusy(string $requestId): ?array
    {
        $busy = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_lifecycle_request WHERE state = \'running\''
            . ' OR (state = \'queued\' AND kind NOT IN (\'plugin_upgrade_batch\', \'system_upgrade\')) LIMIT 1',
        );
        if ($busy !== false && $busy !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BUSY, '刚才已经有别的安装或升级开始了，做完后再试', [], $requestId);
        }

        return null;
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function checkProof(PackageWriteProof $proof, string $requestId): ?array
    {
        if (!PackageWriteProof::validKey($proof->clientKey)) {
            return ApiOutcome::fail(
                422,
                ErrorCodeRegistry::VALIDATION_FAILED,
                ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED),
                ['idempotency_key' => [ErrorText::detail('idempotency_key_invalid')]],
                $requestId,
            );
        }
        if (!PackageGate::isTrustedNetwork($proof->clientIp, $this->trustedCidrs)) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId);
        }

        return null;
    }

    /**
     * 同键同体返回已登记的申请，同键异体拒绝；没有登记过返回 null。
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function replay(PackageWriteProof $proof, string $semanticHash, string $requestId): ?array
    {
        $task = (new DbalLifecycleQueue($this->connection))->findByRequestId($proof->clientKey);
        if ($task === null) {
            return null;
        }
        if (!hash_equals($task->requestHash, $semanticHash)) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED, ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED), [], $requestId);
        }

        return ApiOutcome::ok(['request_id' => $task->publicId, 'state' => $task->state], $requestId);
    }

    /** 只收客户端真正表达的意图；版本与会话会随执行和重登变化，混进来会让合法重试被判成异体。 */
    private static function semanticHash(
        OrgActor $actor,
        string $kind,
        string $target,
        string $source,
        ?string $toVersion,
        bool $deletePluginRow,
        ?int $packageFileId,
        ?string $packageSha256,
        ?string $items,
        ?PackageWriteProof $proof,
    ): string {
        return hash('sha256', json_encode([
            'kind' => $kind,
            'target' => $target,
            'source' => $source,
            'to_version' => $toVersion,
            'purge_data' => $deletePluginRow,
            'package_file_id' => $packageFileId,
            'package_sha256' => $packageSha256,
            'items' => $items,
            'user_id' => $actor->userId,
            'body_hash' => $proof?->requestHash,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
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
        ?string $packageSha256 = null,
        ?PackageWriteProof $proof = null,
        ?int $stateVersion = null,
    ): array {
        $unsupported = $this->rejectUnexecutable($kind, $requestId);
        if ($unsupported !== null) {
            return $unsupported;
        }
        $authorization = $actor->sessionId === null
            ? null
            : $this->authorization->snapshot($actor->userId, $actor->sessionId);
        if ($authorization === null) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::detail('package_request_revoked'), [], $requestId);
        }
        // 网页与 CLI 都登记同一种统一生命周期申请；网页进程绝不在这里直接执行包。
        $clientKey = $proof === null ? 'pkg_' . bin2hex(random_bytes(16)) : $proof->clientKey;
        $operation = SudoOperation::tryFrom($kind);
        if ($proof !== null && $operation === null) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = [
            'package_file_id' => $packageFileId,
            'package_sha256' => $packageSha256,
            'items' => $items,
            'authorization' => $authorization,
        ];
        $semanticHash = self::semanticHash($actor, $kind, $target, $source, $toVersion, $deletePluginRow, $packageFileId, $packageSha256, $items, $proof);
        try {
            // 凭据消费与入队同事务：入队被拒时凭据一并退回，用户不必重做二次验证。
            $task = $this->connection->transactional(function () use (
                $actor, $kind, $target, $source, $clientKey, $semanticHash, $payload, $fromVersion, $toVersion,
                $deletePluginRow, $proof, $operation, $authorization, $packageSha256, $stateVersion,
            ): LifecycleTask {
                $binding = null;
                if ($proof !== null) {
                    $approvalId = $this->lifecycleSudo()->consumeApproval($proof->sudoToken, new SudoScope(
                        $actor->userId,
                        (string) $authorization['session_id'],
                        $authorization['authz_version'],
                        $operation,
                        $target,
                        $toVersion,
                        $packageSha256,
                        $proof->requestHash,
                    ));
                    $binding = new LifecycleRequestBinding(
                        sessionId: $authorization['session_id'],
                        authzVersion: $authorization['authz_version'],
                        expectedStateVersion: $stateVersion,
                        approvalId: is_numeric($approvalId) ? (int) $approvalId : null,
                    );
                }

                return (new DbalLifecycleQueue($this->connection, $actor->userId))->enqueue(
                    $kind,
                    $target,
                    $source,
                    $clientKey,
                    $semanticHash,
                    'user',
                    'user:' . $actor->userId,
                    $payload,
                    $fromVersion,
                    $toVersion,
                    $deletePluginRow,
                    $binding,
                );
            });
        } catch (LifecycleException | SudoException $error) {
            // 并发的同键重试可能刚把申请登记成功，这时要返回那一份而不是占用或凭据错误。
            $replayed = $proof === null ? null : $this->replay($proof, $semanticHash, $requestId);
            if ($replayed !== null) {
                return $replayed;
            }
            if ($error instanceof SudoException) {
                return ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), [], $requestId);
            }
            $status = in_array($error->errorCode, [ErrorCodeRegistry::PLUGIN_BUSY, ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED], true) ? 409 : 422;

            return ApiOutcome::fail(
                $status,
                $error->errorCode,
                $error->problems !== [] ? implode('；', $error->problems) : 'request registration failed; please try again later',
                [],
                $requestId,
            );
        }

        return ApiOutcome::ok([
            'request_id' => $task->publicId,
            'state' => $task->state,
        ], $requestId);
    }

    private function lifecycleSudo(): LifecycleSudoService
    {
        return $this->sudoService ?? new LifecycleSudoService(
            new DatabaseSudoStore($this->connection),
            new DatabaseSudoVerifier($this->connection),
        );
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function rejectUnexecutable(string $kind, string $requestId): ?array
    {
        if (in_array($kind, self::WEB_EXECUTABLE_KINDS, true)) {
            return null;
        }
        $system = $kind === 'system_upgrade';

        return ApiOutcome::fail(
            403,
            $system ? ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN : ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN,
            ErrorText::detail($system ? 'system_update_web_unsupported' : 'package_web_unsupported'),
            [],
            $requestId,
        );
    }

    /** 只把上传字节存成安装包文件，不解析成可执行代码。 */
    private function storePackage(string $fileName, string $bytes, int $uploaderId): int
    {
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
        $safeName = $fileName === '' ? '安装包.json' : $fileName;
        $dialect = $this->resolveDialect();
        $params = [
            'original_name' => mb_substr($safeName, 0, 255),
            'size_bytes' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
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
        $version = $this->connection->fetchOne(
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state <> \'uninstalled\'',
            [$code],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array{version: string, state_version: ?int}|null */
    private function installedRow(string $code): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT version, state_version FROM sand_system_plugin WHERE code = ? AND state <> \'uninstalled\'',
            [$code],
        );
        if (!is_array($row) || !is_string($row['version'])) {
            return null;
        }

        return [
            'version' => $row['version'],
            'state_version' => is_numeric($row['state_version']) ? (int) $row['state_version'] : null,
        ];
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
