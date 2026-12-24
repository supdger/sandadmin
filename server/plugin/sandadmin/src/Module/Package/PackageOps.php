<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Plugin\PluginManifestLoader;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\PluginMenuEntry;
use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Module\Lifecycle\PackageQuarantine;
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Lifecycle\SudoService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/**
 * 插件与系统升级的网页申请入口。
 * 网页只做门禁校验、上传隔离与登记 queued 申请单，绝不推进进度、绝不解包或执行代码；
 * 所有真实业务动作由独立生命周期执行器（LifecycleWorker）完成。
 */
final class PackageOps
{
    private const IDEMPOTENCY_PATTERN = '/\A[A-Za-z0-9._~-]{1,128}\z/';

    private const PLUGIN_CODE_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    private const SINGLE_FLIGHT_LOCK_KEY = 'host.package.enqueue';

    private const ACTIVE_STATES = ['enabled', 'installed'];

    private const INSTALLED_STATES = ['enabled', 'disabled', 'installed', 'upgrading', 'uninstalling'];

    private readonly string $repoRoot;

    private readonly ?string $buildManifest;

    /** @var list<string>|null */
    private readonly ?array $trustedCidrs;

    private readonly ?SudoService $sudoService;

    private readonly ?PackageQuarantine $quarantine;

    private ?SqlDialect $dialect = null;

    private ?SudoScope $pendingSudoScope = null;

    private ?string $pendingSudoToken = null;

    /**
     * @param list<string>|null $trustedCidrs
     */
    public function __construct(
        private readonly Connection $connection,
        ?string $repoRoot = null,
        ?string $buildManifest = null,
        ?array $trustedCidrs = null,
        ?SudoService $sudoService = null,
        ?PackageQuarantine $quarantine = null,
    ) {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 6);
        $this->buildManifest = $buildManifest;
        $this->trustedCidrs = $trustedCidrs;
        $this->sudoService = $sudoService;
        $this->quarantine = $quarantine;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function overview(string $requestId): array
    {
        return ApiOutcome::ok([
            'compiled' => PackageGate::compiled($this->buildManifest),
            'package_ops_enabled' => PackageGate::opsEnabled($this->buildManifest),
            'signature_required' => true,
        ], $requestId);
    }

    /**
     * 真实市场清单（纯只读）：不捏造任何模拟条目，仅返回真实已登记插件状态。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function market(string $requestId): array
    {
        return ApiOutcome::ok(['items' => $this->loadPluginItems(false)], $requestId);
    }

    /**
     * 已安装插件清单（纯只读）：直查 sand_system_plugin，排除 uninstalled。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function installed(string $requestId): array
    {
        return ApiOutcome::ok(['items' => $this->loadPluginItems(true)], $requestId);
    }

    /**
     * 插件详情（纯只读）。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function showPlugin(string $code, string $requestId): array
    {
        $row = $this->findPluginRow($code);
        if ($row === null) {
            return ApiOutcome::fail(
                404,
                ErrorCodeRegistry::PLUGIN_NOT_FOUND,
                ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_FOUND),
                [],
                $requestId,
            );
        }

        return ApiOutcome::ok($this->formatPluginRow($row), $requestId);
    }

    /**
     * 运行期启用插件清单（GET /api/admin/v1/plugins/runtime），严格对齐 PluginRuntimeManifest。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function runtimeManifest(int $authzVersion, string $requestId): array
    {
        $assembly = $this->loadAssemblyMeta();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT code, version, state FROM sand_system_plugin'
            . ' WHERE state IN (\'enabled\', \'installed\')'
            . ' ORDER BY code ASC',
        );
        $manifests = new PluginManifestLoader($this->repoRoot . '/server/plugin');
        $plugins = [];
        foreach ($rows as $row) {
            $app = is_string($row['code'] ?? null) ? $row['code'] : '';
            $version = is_string($row['version'] ?? null) ? $row['version'] : '';
            if ($app === '' || $version === '') {
                continue;
            }
            $manifest = $manifests->load($app);
            $plugins[] = [
                'app' => $app,
                'version' => $version,
                'state' => 'enabled',
                'derived_state' => 'ready',
                'state_version' => $assembly['state_version'],
                'route_prefix' => '/api/admin/v1/plugin/' . $app . '/',
                'frontend_route_prefix' => '/plugin/' . $app . '/',
                'frontend_entry' => $manifest->frontendEntry,
                'menu_keys' => self::runtimeMenuKeys($app, $manifest->menus),
                'extension_slots' => $manifest->extensionSlots,
                'active_release_id' => $assembly['release_id'],
            ];
        }

        return ApiOutcome::ok([
            'assembly_release_id' => $assembly['release_id'],
            'assembly_sha256' => $assembly['sha256'],
            'state_version' => $assembly['state_version'],
            'authz_version' => max(0, $authzVersion),
            'generated_time' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(DATE_ATOM),
            'plugins' => $plugins,
        ], $requestId);
    }

    /**
     * @param list<PluginMenuEntry> $entries
     *
     * @return list<string>
     */
    private static function runtimeMenuKeys(string $app, array $entries): array
    {
        $keys = ['plugin:' . $app];
        self::appendRuntimeMenuKeys($entries, 'plugin:' . $app, $keys);

        return array_values(array_unique($keys));
    }

    /**
     * @param list<PluginMenuEntry> $entries
     * @param list<string> $keys
     */
    private static function appendRuntimeMenuKeys(array $entries, string $parent, array &$keys): void
    {
        foreach ($entries as $entry) {
            $key = $parent . ':' . $entry->key;
            $keys[] = $key;
            if ($entry->children !== []) {
                self::appendRuntimeMenuKeys($entry->children, $key, $keys);
            }
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function updateStatus(string $requestId): array
    {
        return ApiOutcome::ok($this->statusBody(), $requestId);
    }

    /**
     * 离线回环探测 + 真实版本状态刷新（无演示更新版本）。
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

    /**
     * 1.0 退役系统在线更新演示写入口：生产编译态返回 404，开发态返回 403。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function startUpdate(OrgActor $actor, string $requestId): array
    {
        if ($actor->userId <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (PackageGate::compiled($this->buildManifest)) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
        }
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }

        return ApiOutcome::fail(
            403,
            ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN,
            ErrorText::forCode(ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN),
            [],
            $requestId,
        );
    }

    /**
     * @param array<string, mixed>|null $requestPayload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function install(
        string $code,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?string $targetVersion = null,
        ?array $requestPayload = null,
    ): array {
        if (preg_match(self::PLUGIN_CODE_PATTERN, $code) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = $requestPayload ?? ($targetVersion === null ? [] : ['target_version' => $targetVersion]);
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginInstall,
            $code,
            $targetVersion,
            null,
            SudoScope::hashPayload($payload),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_install', $code, $targetVersion, null, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            return $busy;
        }
        if ($this->installedVersion($code) !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED), [], $requestId);
        }

        return $this->enqueue(
            $actor,
            'plugin_install',
            $code,
            'official',
            null,
            $targetVersion,
            null,
            null,
            null,
            $authzVersion,
            $idempotencyKey,
            $requestId,
            null,
            '',
            $payload,
        );
    }

    /**
     * @param array<string, mixed>|null $requestPayload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function upgrade(
        string $code,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?string $targetVersion = null,
        ?array $requestPayload = null,
    ): array {
        if (preg_match(self::PLUGIN_CODE_PATTERN, $code) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = $requestPayload ?? ($targetVersion === null ? [] : ['target_version' => $targetVersion]);
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginUpgrade,
            $code,
            $targetVersion,
            null,
            SudoScope::hashPayload($payload),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_upgrade', $code, $targetVersion, null, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            return $busy;
        }
        $current = $this->installedVersion($code);
        if ($current === null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED), [], $requestId);
        }
        if ($targetVersion !== null && version_compare($targetVersion, $current, '<=')) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_VERSION_INCOMPATIBLE), [], $requestId);
        }

        return $this->enqueue(
            $actor,
            'plugin_upgrade',
            $code,
            'official',
            $current,
            $targetVersion,
            null,
            null,
            null,
            $authzVersion,
            $idempotencyKey,
            $requestId,
            null,
            '',
            $payload,
        );
    }

    /**
     * 启用已安装插件（源码态与生产编译态均受控开放，要求超管+内网+sudo+幂等）。
     *
     * @param array<string, mixed>|null $requestPayload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function enable(
        string $code,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?int $expectedStateVersion = null,
        string $reason = '',
        ?array $requestPayload = null,
    ): array {
        if (preg_match(self::PLUGIN_CODE_PATTERN, $code) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = $requestPayload ?? self::stateChangeRequestPayload($expectedStateVersion, $reason);
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginEnable,
            $code,
            null,
            null,
            SudoScope::hashPayload($payload),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_enable', $code, null, null, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            return $busy;
        }
        $plugin = $this->findPluginRow($code);
        if ($plugin === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_FOUND), [], $requestId);
        }
        $state = is_string($plugin['state'] ?? null) ? $plugin['state'] : '';
        if ($state === 'uninstalled') {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED), [], $requestId);
        }
        if (in_array($state, self::ACTIVE_STATES, true)) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_ENABLED), [], $requestId);
        }
        if ($state === 'broken') {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BROKEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BROKEN), [], $requestId);
        }
        $currentVersion = is_string($plugin['version'] ?? null) ? $plugin['version'] : null;

        return $this->enqueue(
            $actor,
            'plugin_enable',
            $code,
            'official',
            $currentVersion,
            $currentVersion,
            null,
            null,
            null,
            $authzVersion,
            $idempotencyKey,
            $requestId,
            $expectedStateVersion,
            $reason,
            $payload,
        );
    }

    /**
     * 停用已启用插件（源码态与生产编译态均受控开放，要求超管+内网+sudo+幂等）。
     *
     * @param array<string, mixed>|null $requestPayload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function disable(
        string $code,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?int $expectedStateVersion = null,
        string $reason = '',
        ?array $requestPayload = null,
    ): array {
        if (preg_match(self::PLUGIN_CODE_PATTERN, $code) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = $requestPayload ?? self::stateChangeRequestPayload($expectedStateVersion, $reason);
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginDisable,
            $code,
            null,
            null,
            SudoScope::hashPayload($payload),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_disable', $code, null, null, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            return $busy;
        }
        $plugin = $this->findPluginRow($code);
        if ($plugin === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_FOUND), [], $requestId);
        }
        $state = is_string($plugin['state'] ?? null) ? $plugin['state'] : '';
        if ($state === 'uninstalled') {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_NOT_INSTALLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_INSTALLED), [], $requestId);
        }
        if ($state === 'disabled') {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_DISABLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_DISABLED), [], $requestId);
        }
        $currentVersion = is_string($plugin['version'] ?? null) ? $plugin['version'] : null;

        return $this->enqueue(
            $actor,
            'plugin_disable',
            $code,
            'official',
            $currentVersion,
            $currentVersion,
            null,
            null,
            null,
            $authzVersion,
            $idempotencyKey,
            $requestId,
            $expectedStateVersion,
            $reason,
            $payload,
        );
    }

    /**
     * 卸载插件：D03 红线绝不开放删表入口，purge=true 一律 422 PLUGIN_PURGE_FORBIDDEN。
     *
     * @param array<string, mixed>|null $requestPayload
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function uninstall(
        string $code,
        bool $purge,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?array $requestPayload = null,
    ): array {
        if ($purge) {
            return ApiOutcome::fail(
                422,
                ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN,
                ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PURGE_FORBIDDEN),
                [],
                $requestId,
            );
        }
        if (preg_match(self::PLUGIN_CODE_PATTERN, $code) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $payload = $requestPayload ?? ['purge_data' => false];
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginUninstall,
            $code,
            null,
            null,
            SudoScope::hashPayload($payload),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_uninstall', $code, null, null, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            return $busy;
        }
        $current = $this->installedVersion($code);
        if ($current === null) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_NOT_FOUND), [], $requestId);
        }

        return $this->enqueue(
            $actor,
            'plugin_uninstall',
            $code,
            'official',
            $current,
            null,
            null,
            null,
            null,
            $authzVersion,
            $idempotencyKey,
            $requestId,
            null,
            '',
            $payload,
        );
    }

    /**
     * 批量升级：模拟市场已删除，无真实可升级目标时如实返回 UPDATE_NOT_AVAILABLE。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function upgradeAll(
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
    ): array {
        $denied = $this->guardWrite(
            $actor,
            SudoOperation::PluginUpgrade,
            '*',
            null,
            null,
            SudoScope::hashPayload([]),
            $clientIp,
            $sudoToken,
            $sessionId,
            $authzVersion,
            $requestId,
        );
        if ($denied !== null) {
            return $denied;
        }

        return ApiOutcome::fail(
            409,
            ErrorCodeRegistry::UPDATE_NOT_AVAILABLE,
            ErrorText::forCode(ErrorCodeRegistry::UPDATE_NOT_AVAILABLE),
            [],
            $requestId,
        );
    }

    /**
     * 真实 ZIP 上传隔离与申请登记：
     * Web 进程只做流式魔数/体积检查、只读身份核对与不可执行隔离落盘，绝不解包或执行包内代码。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function uploadFile(
        string $fileName,
        string $sourcePath,
        string $pluginCode,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        ?string $targetVersion = null,
    ): array {
        if ($actor->userId <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        if (PackageGate::compiled($this->buildManifest)) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
        }
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }
        if (!PackageGate::opsEnabled($this->buildManifest)) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::WEB_CHANNEL_DISABLED, ErrorText::forCode(ErrorCodeRegistry::WEB_CHANNEL_DISABLED), [], $requestId);
        }
        if (!PackageGate::isTrustedNetwork($clientIp, $this->trustedCidrs)) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId);
        }
        if (preg_match(self::PLUGIN_CODE_PATTERN, $pluginCode) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }

        $quarantine = $this->resolveQuarantine();
        $staged = $quarantine->ingestFile($fileName, $sourcePath);
        if (!$staged['ok']) {
            return ApiOutcome::fail($staged['status'], $staged['code'], $staged['message'], [], $requestId);
        }

        $packageHash = $staged['sha256'];
        // 只读 zip 目录和根清单核对真实插件身份；这里不解包、不落地，网页请求不能凭文件名或客户端字段指定别的目标插件。
        $inspection = PackageArchive::inspect($staged['path'], $packageHash);
        $packageManifest = $inspection['manifest'];
        if (!$packageManifest instanceof PluginPackageManifest || $packageManifest->app !== $pluginCode) {
            $this->removeFileQuietly($staged['path']);

            return ApiOutcome::fail(422, ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_PACKAGE_INVALID), [], $requestId);
        }

        $payload = [
            'mode' => 'install',
            'plugin_code' => $pluginCode,
            'package_sha256' => $packageHash,
        ];
        $sudoDenied = $this->bindSudo(
            new SudoScope(
                userId: $actor->userId,
                sessionId: $sessionId,
                authzVersion: $authzVersion,
                operation: SudoOperation::PluginInstall,
                pluginCode: $pluginCode,
                targetVersion: $targetVersion,
                packageHash: $packageHash,
                requestHash: SudoScope::hashPayload($payload),
            ),
            $sudoToken,
            $requestId,
        );
        if ($sudoDenied !== null) {
            $this->removeFileQuietly($staged['path']);

            return $sudoDenied;
        }
        $replayed = $this->checkIdempotency($idempotencyKey, 'plugin_install', $pluginCode, $targetVersion, $packageHash, $requestId, SudoScope::hashPayload($payload));
        if ($replayed !== null) {
            $this->removeFileQuietly($staged['path']);

            return $replayed;
        }
        $busy = $this->checkSingleFlight($requestId);
        if ($busy !== null) {
            $this->removeFileQuietly($staged['path']);

            return $busy;
        }
        if ($this->installedVersion($pluginCode) !== null) {
            $this->removeFileQuietly($staged['path']);

            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_ALREADY_INSTALLED), [], $requestId);
        }

        try {
            $result = $this->enqueue(
                $actor,
                'plugin_install',
                $pluginCode,
                'upload',
                null,
                $targetVersion,
                null,
                null,
                $packageHash,
                $authzVersion,
                $idempotencyKey,
                $requestId,
                null,
                '',
                $payload,
                [
                    'original_name' => $staged['original_name'],
                    'path' => $staged['path'],
                    'size_bytes' => $staged['size_bytes'],
                    'sha256' => $packageHash,
                ],
            );
        } catch (\Throwable $error) {
            $this->removeFileQuietly($staged['path']);
            throw $error;
        }
        if ($result['status'] !== 200) {
            $this->removeFileQuietly($staged['path']);
        }

        return $result;
    }

    /**
     * 兼容旧字节入参签名的上传薄封装：仅接受真实 ZIP 字节流并走流式隔离，不再按 JSON 解析。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function upload(
        string $fileName,
        string $bytes,
        OrgActor $actor,
        string $requestId,
        string $clientIp = '127.0.0.1',
        ?string $sudoToken = null,
        string $sessionId = '',
        int $authzVersion = 1,
        ?string $idempotencyKey = null,
        string $pluginCode = '',
        ?string $targetVersion = null,
    ): array {
        $tempFile = tempnam(sys_get_temp_dir(), 'sand-pkg-up-');
        if (!is_string($tempFile)) {
            return ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
        }
        try {
            file_put_contents($tempFile, $bytes);

            return $this->uploadFile(
                $fileName,
                $tempFile,
                $pluginCode,
                $actor,
                $requestId,
                $clientIp,
                $sudoToken,
                $sessionId,
                $authzVersion,
                $idempotencyKey,
                $targetVersion,
            );
        } finally {
            $this->removeFileQuietly($tempFile);
        }
    }

    /**
     * 已退役：网页轮询严禁推进生命周期进度，所有执行统一交由独立 LifecycleWorker。
     * 保留空操作签名仅用于不破坏尚未切换的跨包集成测试编译检查。
     *
     * @deprecated 由独立 LifecycleWorker 异步推进
     */
    public function advance(string $publicId): void
    {
        unset($publicId);
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function guardWrite(
        OrgActor $actor,
        SudoOperation $operation,
        string $pluginCode,
        ?string $targetVersion,
        ?string $packageHash,
        string $requestHash,
        string $clientIp,
        ?string $sudoToken,
        string $sessionId,
        int $authzVersion,
        string $requestId,
    ): ?array {
        if ($actor->userId <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        $compiled = PackageGate::compiled($this->buildManifest);
        if ($compiled && !$operation->allowedInCompiled()) {
            return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
        }
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN), [], $requestId);
        }
        if (!$operation->allowedInCompiled() && !PackageGate::opsEnabled($this->buildManifest)) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::WEB_CHANNEL_DISABLED, ErrorText::forCode(ErrorCodeRegistry::WEB_CHANNEL_DISABLED), [], $requestId);
        }
        if (!PackageGate::isTrustedNetwork($clientIp, $this->trustedCidrs)) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED, ErrorText::forCode(ErrorCodeRegistry::NETWORK_BOUNDARY_REJECTED), [], $requestId);
        }

        return $this->bindSudo(
            new SudoScope(
                userId: $actor->userId,
                sessionId: $sessionId,
                authzVersion: $authzVersion,
                operation: $operation,
                pluginCode: $pluginCode,
                targetVersion: $targetVersion,
                packageHash: $packageHash,
                requestHash: $requestHash,
            ),
            $sudoToken,
            $requestId,
        );
    }

    /**
     * 绑定待消费 sudo 凭据；真正消费与申请登记在同一数据库事务内完成。
     *
     * @return array{status: int, body: array<string, mixed>}|null
     */
    private function bindSudo(SudoScope $scope, ?string $sudoToken, string $requestId): ?array
    {
        $this->pendingSudoScope = null;
        $this->pendingSudoToken = null;
        if ($this->sudoService === null) {
            if ($sudoToken === null || trim($sudoToken) === '') {
                return ApiOutcome::fail(403, ErrorCodeRegistry::SUDO_REQUIRED, ErrorText::forCode(ErrorCodeRegistry::SUDO_REQUIRED), [], $requestId);
            }

            return ApiOutcome::fail(422, ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, ErrorText::forCode(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID), [], $requestId);
        }
        if ($sudoToken === null || trim($sudoToken) === '') {
            return ApiOutcome::fail(403, ErrorCodeRegistry::SUDO_REQUIRED, ErrorText::forCode(ErrorCodeRegistry::SUDO_REQUIRED), [], $requestId);
        }
        if (trim($scope->sessionId) === '' || $scope->authzVersion <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, ErrorText::forCode(ErrorCodeRegistry::UNAUTHENTICATED), [], $requestId);
        }
        $this->pendingSudoScope = $scope;
        $this->pendingSudoToken = trim($sudoToken);

        return null;
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function checkIdempotency(
        ?string $idempotencyKey,
        string $kind,
        string $targetCode,
        ?string $toVersion,
        ?string $packageHash,
        string $requestId,
        string $requestHash,
    ): ?array {
        if ($idempotencyKey === null || $idempotencyKey === '') {
            return null;
        }
        if (preg_match(self::IDEMPOTENCY_PATTERN, $idempotencyKey) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }
        $existing = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id,'
            . ' kind, target_code, to_version, package_sha256, state, request_hash'
            . ' FROM sand_system_lifecycle_request'
            . ' WHERE request_id = :key LIMIT 1',
            ['key' => $idempotencyKey],
        );
        if (!is_array($existing)) {
            return null;
        }
        $storedRequestHash = is_string($existing['request_hash'] ?? null) ? $existing['request_hash'] : '';
        $same = ($existing['kind'] ?? null) === $kind
            && ($existing['target_code'] ?? null) === $targetCode
            && ($existing['to_version'] ?? null) === $toVersion
            && ($existing['package_sha256'] ?? null) === $packageHash
            && hash_equals($storedRequestHash, $requestHash);
        if (!$same) {
            return ApiOutcome::fail(
                409,
                ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED,
                ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED),
                [],
                $requestId,
            );
        }

        return ApiOutcome::ok([
            'request_id' => is_string($existing['public_id'] ?? null) ? $existing['public_id'] : '',
            'state' => is_string($existing['state'] ?? null) ? $existing['state'] : 'queued',
        ], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>}|null */
    private function checkSingleFlight(string $requestId): ?array
    {
        $busy = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_lifecycle_request WHERE state IN (\'queued\', \'running\') LIMIT 1',
        );
        if ($busy !== false && $busy !== null) {
            return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BUSY, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BUSY), [], $requestId);
        }

        return null;
    }

    /**
     * sudo 消费、幂等裁决、文件登记与申请登记在同一个数据库事务内完成。
     * 同键同体在消费前重放原结果；消费后任何写入失败都随事务回滚，凭据不被烧掉。
     *
     * @param array<string, mixed> $payload
     * @param array{original_name: string, path: string, size_bytes: int, sha256: string}|null $file
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function enqueue(
        OrgActor $actor,
        string $kind,
        string $target,
        string $source,
        ?string $fromVersion,
        ?string $toVersion,
        ?string $items,
        ?int $packageFileId,
        ?string $packageHash,
        int $authzVersion,
        ?string $idempotencyKey,
        string $requestId,
        ?int $expectedStateVersion = null,
        string $reason = '',
        array $payload = [],
        ?array $file = null,
    ): array {
        $scope = $this->pendingSudoScope;
        $sudoToken = $this->pendingSudoToken;
        if ($scope === null || $sudoToken === null || $this->sudoService === null) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::SUDO_REQUIRED, ErrorText::forCode(ErrorCodeRegistry::SUDO_REQUIRED), [], $requestId);
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '' && preg_match(self::IDEMPOTENCY_PATTERN, $idempotencyKey) !== 1) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), [], $requestId);
        }

        $clientKey = ($idempotencyKey !== null && $idempotencyKey !== '')
            ? $idempotencyKey
            : 'pkg_' . bin2hex(random_bytes(16));
        $requestHash = $scope->requestHash;
        $lockKey = self::SINGLE_FLIGHT_LOCK_KEY;
        $this->connection->beginTransaction();
        try {
            try {
                $approvalId = $this->sudoService->consumeApproval($sudoToken, $scope);
            } catch (SudoException $error) {
                $this->rollbackQuietly();

                return ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), [], $requestId);
            }
            $lockSql = 'SELECT id FROM sand_system_lock WHERE lock_key = :lock_key FOR UPDATE';
            $lockParams = ['lock_key' => $lockKey];
            $locked = $this->connection->fetchOne($lockSql, $lockParams);
            if ($locked === false || $locked === null) {
                $this->ensureFlightLockRow($lockKey);
                $locked = $this->connection->fetchOne($lockSql, $lockParams);
            }
            if ($locked === false || $locked === null) {
                $this->rollbackQuietly();

                return ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId);
            }
            $existingKey = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_lifecycle_request WHERE request_id = :key LIMIT 1',
                ['key' => $clientKey],
            );
            if ($existingKey !== false && $existingKey !== null) {
                $this->rollbackQuietly();

                return $this->insertConflictOutcome($clientKey, $kind, $target, $toVersion, $packageHash, $requestHash, $requestId);
            }
            $busy = $this->connection->fetchOne(
                'SELECT 1 FROM sand_system_lifecycle_request WHERE state IN (\'queued\', \'running\') LIMIT 1',
            );
            if ($busy !== false && $busy !== null) {
                $this->rollbackQuietly();

                return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BUSY, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BUSY), [], $requestId);
            }
            $dialect = $this->resolveDialect();
            if ($file !== null) {
                $packageFileId = $this->recordQuarantinedFile(
                    $file['original_name'],
                    $file['path'],
                    $file['size_bytes'],
                    $file['sha256'],
                    $actor->userId,
                );
            }

            // 请求体只参与 sudo/幂等摘要；执行器选项必须由服务端按受信来源重建，浏览器不得注入 zip、签名或验签开关。
            $executorPayload = ['request_hash' => $requestHash];
            if ($packageHash !== null) {
                $executorPayload['sha256'] = $packageHash;
            }
            if ($file !== null) {
                $executorPayload['zip'] = $file['path'];
                $executorPayload['original_name'] = $file['original_name'];
            }
            if ($expectedStateVersion !== null) {
                $executorPayload['expected_state_version'] = $expectedStateVersion;
            }
            if ($reason !== '') {
                $executorPayload['reason'] = mb_substr($reason, 0, 480);
            }
            $payloadJson = json_encode($executorPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $params = [
                'kind' => $kind,
                'target' => $target,
                'from_version' => $fromVersion,
                'to_version' => $toVersion,
                'source' => $source,
                'purge' => 0,
                'by' => $actor->userId,
                'request_id' => $clientKey,
                'authz_version' => max(1, $scope->authzVersion),
                'package_file_id' => $packageFileId,
                'package_sha256' => $packageHash,
                'items' => $items,
                'payload' => $payloadJson,
                'session_id' => ctype_digit($scope->sessionId) ? (int) $scope->sessionId : null,
                'expected_state_version' => $expectedStateVersion,
                'reason' => $reason === '' ? null : mb_substr($reason, 0, 480),
                'request_hash' => $requestHash,
                'actor_type' => 'user',
                'actor_ref' => (string) $actor->userId,
                'approval_id' => ctype_digit($approvalId) ? (int) $approvalId : null,
            ];
            $idColumn = '';
            $idValue = '';
            $idPolicy = LegacyIdPolicy::current();
            if ($idPolicy->useExplicitId(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, 'Sandadmin\\Module\\Package\\PackageOps::enqueue')) {
                $params['id'] = $idPolicy->nextFor(LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST, 'Sandadmin\\Module\\Package\\PackageOps::enqueue');
                $idColumn = 'id, ';
                $idValue = ':id, ';
            }
            $inserted = $dialect->insertAndReturn(
                $this->connection,
                'INSERT INTO sand_system_lifecycle_request ('
                . ' ' . $idColumn . 'kind, target_code, from_version, to_version, source, purge_data,'
                . ' package_file_id, package_sha256, items, state, stage, authz_version, progress,'
                . ' requested_by, request_id, executor_id, payload, session_id, expected_state_version, reason,'
                . ' request_hash, actor_type, actor_ref, approval_id'
                . ' ) VALUES ('
                . ' ' . $idValue . ':kind, :target, :from_version, :to_version, :source, (:purge <> 0),'
                . ' :package_file_id, :package_sha256, ' . $dialect->jsonParameter(':items')
                . ', \'queued\', \'queued\', :authz_version, 0, :by, :request_id, NULL,'
                . ' ' . $dialect->jsonParameter(':payload') . ', :session_id, :expected_state_version, :reason,'
                . ' :request_hash, :actor_type, :actor_ref, :approval_id'
                . ' )',
                $params,
                'sand_system_lifecycle_request',
                ['public_id'],
            );
            $publicId = $inserted['public_id'] ?? null;
            $this->connection->commit();

            return ApiOutcome::ok([
                'request_id' => is_string($publicId) ? $publicId : '',
                'state' => 'queued',
            ], $requestId);
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $error) {
            $this->rollbackQuietly();

            return $this->insertConflictOutcome($clientKey, $kind, $target, $toVersion, $packageHash, $requestHash, $requestId);
        } catch (\Throwable $error) {
            $this->rollbackQuietly();
            throw $error;
        }
    }

    /** 单飞互斥行只承载锁语义；业务单飞裁决发生在同一事务的锁内复查。 */
    private function ensureFlightLockRow(string $lockKey): void
    {
        $dialect = $this->resolveDialect();
        $utc = new \DateTimeZone('UTC');
        $format = $dialect->isMysql() ? 'Y-m-d H:i:s.v' : 'Y-m-d H:i:s.vP';
        $now = (new \DateTimeImmutable('now', $utc))->format($format);
        $this->connection->executeStatement(
            'INSERT INTO sand_system_lock (lock_key, fence_token, create_time, update_time)'
            . ' VALUES (:lock_key, 0, :create_time, :update_time) '
            . $dialect->upsertNothingClause(['lock_key']),
            [
                'lock_key' => $lockKey,
                'create_time' => $now,
                'update_time' => $now,
            ],
        );
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->connection->rollBack();
        } catch (\Throwable) {
            // 连接本身失败时保留原始错误，不用回滚异常覆盖它。
        }
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function insertConflictOutcome(
        string $clientKey,
        string $kind,
        string $targetCode,
        ?string $toVersion,
        ?string $packageHash,
        string $requestHash,
        string $requestId,
    ): array {
        $existing = $this->connection->fetchAssociative(
            'SELECT ' . $this->resolveDialect()->textExpression('public_id') . ' AS public_id,'
            . ' state, kind, target_code, to_version, package_sha256, request_hash'
            . ' FROM sand_system_lifecycle_request WHERE request_id = :key LIMIT 1',
            ['key' => $clientKey],
        );
        if (is_array($existing)) {
            $storedHash = is_string($existing['request_hash'] ?? null) ? $existing['request_hash'] : '';
            if (($existing['kind'] ?? null) === $kind
                && ($existing['target_code'] ?? null) === $targetCode
                && ($existing['to_version'] ?? null) === $toVersion
                && ($existing['package_sha256'] ?? null) === $packageHash
                && hash_equals($storedHash, $requestHash)) {
                return ApiOutcome::ok([
                    'request_id' => is_string($existing['public_id'] ?? null) ? $existing['public_id'] : '',
                    'state' => is_string($existing['state'] ?? null) ? $existing['state'] : 'queued',
                ], $requestId);
            }

            return ApiOutcome::fail(
                409,
                ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED,
                ErrorText::forCode(ErrorCodeRegistry::IDEMPOTENCY_KEY_REUSED),
                [],
                $requestId,
            );
        }

        return ApiOutcome::fail(409, ErrorCodeRegistry::PLUGIN_BUSY, ErrorText::forCode(ErrorCodeRegistry::PLUGIN_BUSY), [], $requestId);
    }

    private function recordQuarantinedFile(
        string $originalName,
        string $storagePath,
        int $sizeBytes,
        string $packageHash,
        int $uploaderId,
    ): int {
        $dialect = $this->resolveDialect();
        $params = [
            'original_name' => mb_substr($originalName, 0, 255),
            'size_bytes' => $sizeBytes,
            'sha256' => $packageHash,
            'storage_key' => basename($storagePath),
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
            . ' ' . $idValue . ':original_name, \'other\', \'application/zip\', \'zip\', :size_bytes, :sha256,'
            . ' :storage_key, \'private\', \'package\', false, :uploader_id'
            . ' )',
            $params,
            'sand_system_file',
            ['id'],
        );

        return OrgSql::int($inserted['id'] ?? null);
    }

    /** @return list<array<string, mixed>> */
    private function loadPluginItems(bool $onlyInstalled): array
    {
        $sql = 'SELECT code, name, version, host_constraint, manifest_sha256, state, install_time'
            . ' FROM sand_system_plugin';
        if ($onlyInstalled) {
            $sql .= ' WHERE state IN (\'enabled\', \'disabled\', \'installed\', \'upgrading\', \'uninstalling\')';
        }
        $sql .= ' ORDER BY code ASC';
        $rows = $this->connection->fetchAllAssociative($sql);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->formatPluginRow($row);
        }

        return $items;
    }

    /** @return array<string, mixed>|null */
    private function findPluginRow(string $code): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT code, name, version, host_constraint, manifest_sha256, state, install_time'
            . ' FROM sand_system_plugin WHERE code = ? LIMIT 1',
            [$code],
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatPluginRow(array $row): array
    {
        $code = is_string($row['code'] ?? null) ? $row['code'] : '';
        $state = is_string($row['state'] ?? null) ? $row['state'] : 'uninstalled';
        $version = is_string($row['version'] ?? null) ? $row['version'] : '';
        $installed = in_array($state, self::INSTALLED_STATES, true);

        return [
            'id' => $code,
            'code' => $code,
            'name' => is_string($row['name'] ?? null) ? $row['name'] : $code,
            'version' => $version,
            'state' => $state,
            'task_state' => $this->taskState($code),
            'rolled_back' => false,
            'signature_verified' => false,
            'description' => '',
            'install_time' => is_string($row['install_time'] ?? null) ? $row['install_time'] : null,
            'latest_version' => null,
            'installed' => $installed,
            'enabled' => in_array($state, self::ACTIVE_STATES, true),
            'upgrade_available' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function statusBody(): array
    {
        $current = KernelApiVersion::CURRENT;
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
        $compiled = PackageGate::compiled($this->buildManifest);

        return [
            'current_version' => $current,
            'latest_version' => null,
            'update_available' => false,
            'online_update_retired' => true,
            'deployment_mode' => $compiled ? 'compiled' : 'development',
            'changes' => [],
            'bundled_plugins' => [],
            'checked_time' => null,
            'compiled' => $compiled,
            'package_ops_enabled' => PackageGate::opsEnabled($this->buildManifest),
            'running_request' => null,
            'last_failed_request' => null,
        ];
    }

    /** @return array{release_id: string, sha256: string, state_version: int} */
    private function loadAssemblyMeta(): array
    {
        $releaseId = 'dev-local';
        $sha = hash('sha256', $releaseId);
        $configured = function_exists('config') ? config('plugin.sandadmin.assembly') : null;
        if (is_array($configured)) {
            if (is_string($configured['release_id'] ?? null) && $configured['release_id'] !== '') {
                $releaseId = $configured['release_id'];
            }
            if (is_string($configured['assembly_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $configured['assembly_sha256']) === 1) {
                $sha = $configured['assembly_sha256'];
            }
        }
        $manifestFile = $this->repoRoot . '/server/config/plugin/sandadmin/assembly/assembly-manifest.json';
        if (is_file($manifestFile) && is_readable($manifestFile)) {
            $rawManifest = file_get_contents($manifestFile);
            $decodedManifest = is_string($rawManifest) ? json_decode($rawManifest, true) : null;
            if (is_array($decodedManifest)) {
                if (is_string($decodedManifest['release_id'] ?? null) && $decodedManifest['release_id'] !== '') {
                    $releaseId = $decodedManifest['release_id'];
                }
                if (is_string($decodedManifest['host_contract_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/', $decodedManifest['host_contract_sha256']) === 1) {
                    $sha = $decodedManifest['host_contract_sha256'];
                }
            }
        }
        $stateVersion = 0;
        try {
            $raw = $this->connection->fetchOne(
                'SELECT value FROM sand_system_setting WHERE ' . $this->resolveDialect()->identifier('key') . ' = ?',
                ['plugin.state_version'],
            );
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_int($decoded) && $decoded >= 0) {
                    $stateVersion = $decoded;
                }
            }
        } catch (\Throwable) {
            $stateVersion = 0;
        }

        return [
            'release_id' => $releaseId,
            'sha256' => $sha,
            'state_version' => $stateVersion,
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
            'SELECT version FROM sand_system_plugin WHERE code = ? AND state IN (\'enabled\', \'disabled\', \'installed\', \'upgrading\', \'uninstalling\') LIMIT 1',
            [$code],
        );

        return is_string($version) ? $version : null;
    }

    /** @return array<string, mixed> */
    private static function stateChangeRequestPayload(?int $expectedStateVersion, string $reason): array
    {
        $payload = [];
        if ($expectedStateVersion !== null) {
            $payload['expected_state_version'] = $expectedStateVersion;
        }
        if ($reason !== '') {
            $payload['reason'] = $reason;
        }

        return $payload;
    }

    private function resolveQuarantine(): PackageQuarantine
    {
        if ($this->quarantine instanceof PackageQuarantine) {
            return $this->quarantine;
        }

        return new PackageQuarantine($this->repoRoot . '/server/runtime/package-quarantine');
    }

    private function resolveDialect(): SqlDialect
    {
        if ($this->dialect === null) {
            $this->dialect = SqlDialect::fromConnection($this->connection);
        }

        return $this->dialect;
    }

    private function removeFileQuietly(string $path): void
    {
        if ($path !== '' && is_file($path)) {
            unlink($path);
        }
    }
}
