<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Application\Plugin\PluginManifestLoader;
use Sandadmin\Domain\Plugin\PluginManifest;
use Sandadmin\Domain\Plugin\PluginMenuEntry;
use Sandadmin\Http\ApiOutcome;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\RuntimeAssembly;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/**
 * 插件与系统升级的网页入口。只提供查询；安装、升级、卸载只能走服务器命令行。
 * 网页没有消费者也没有操作级授权，任何构建和开关下都在读写数据库之前拒绝。
 * 插件列表以账本为准；没有在线市场来源，所以不提供可升级版本。
 */
final class PackageOps
{
    public function __construct(
        private readonly Connection $connection,
        private ?PluginManifestLoader $manifests = null,
    ) {
    }

    private ?SqlDialect $dialect = null;

    /** @return array{status: int, body: array<string, mixed>} */
    public function overview(string $requestId): array
    {
        return ApiOutcome::ok([
            'compiled' => PackageGate::compiled(),
            'package_ops_enabled' => false,
            'signature_required' => true,
        ], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function market(string $requestId): array
    {
        return ApiOutcome::ok(['items' => $this->pluginItems()], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function installed(string $requestId): array
    {
        $items = [];
        foreach ($this->pluginItems() as $item) {
            if ($item['installed'] === true) {
                $items[] = $item;
            }
        }

        return ApiOutcome::ok(['items' => $items], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function showPlugin(string $code, string $requestId): array
    {
        foreach ($this->pluginItems($code) as $item) {
            return ApiOutcome::ok($item, $requestId);
        }

        return ApiOutcome::fail(404, ErrorCodeRegistry::PLUGIN_NOT_FOUND, '插件不存在或已经被卸载', [], $requestId);
    }

    /**
     * 已启用插件的运行清单。总版本取账本全部行之和，任一插件启停、升级、卸载都会变大；离线清除插件行除外。
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function runtimeManifest(RuntimeAssembly $assembly, PluginRuntimeProbe $probe, int $authzVersion, string $requestId): array
    {
        $stateVersion = 0;
        $plugins = [];
        foreach ($this->pluginRecords() as $record) {
            $stateVersion += $record->stateVersion;
            if (!$record->isExecutable()) {
                continue;
            }
            $derived = $probe->runtimeState($record->code);
            $manifest = $derived === PluginRuntimeState::FilesMissing
                ? PluginManifest::empty($record->code)
                : $this->manifest($record->code);
            $plugins[] = [
                'app' => $record->code,
                'version' => $record->version,
                'state' => $record->state->value,
                'derived_state' => $derived->value,
                'state_version' => $record->stateVersion,
                'route_prefix' => '/api/admin/v1/plugin/' . $record->code . '/',
                'frontend_route_prefix' => '/plugin/' . $record->code . '/',
                'frontend_entry' => $manifest->frontendEntry,
                'menu_keys' => self::menuKeys('plugin:' . $record->code, $manifest->menus),
                'extension_slots' => $manifest->extensionSlots,
                'active_release_id' => $assembly->releaseId,
            ];
        }

        return ApiOutcome::ok([
            'assembly_release_id' => $assembly->releaseId,
            'assembly_sha256' => $assembly->sha256,
            'state_version' => $stateVersion,
            'authz_version' => max(0, $authzVersion),
            'generated_time' => gmdate(DATE_ATOM),
            'plugins' => $plugins,
        ], $requestId);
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
        return $this->refuseWrite($actor, $requestId, false);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgrade(string $code, OrgActor $actor, string $requestId): array
    {
        return $this->refuseWrite($actor, $requestId, false);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function uninstall(string $code, bool $deletePluginRow, OrgActor $actor, string $requestId): array
    {
        return $this->refuseWrite($actor, $requestId, false);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upgradeAll(OrgActor $actor, string $requestId): array
    {
        return $this->refuseWrite($actor, $requestId, false);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function upload(string $fileName, string $bytes, OrgActor $actor, string $requestId): array
    {
        return $this->refuseWrite($actor, $requestId, false);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function startUpdate(OrgActor $actor, string $requestId): array
    {
        return $this->refuseWrite($actor, $requestId, true);
    }

    /** 网页进程只登记与查询；统一申请只由独立唯一执行器认领，绝不按轮询假推进。 */
    public function advance(string $publicId): void
    {
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function refuseWrite(OrgActor $actor, string $requestId, bool $system): array
    {
        if ($actor->userId <= 0) {
            return ApiOutcome::fail(401, ErrorCodeRegistry::UNAUTHENTICATED, '请先登录', [], $requestId);
        }
        $code = $system ? ErrorCodeRegistry::SYSTEM_UPDATE_OPERATION_FORBIDDEN : ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN;
        if (!$actor->isSuper) {
            return ApiOutcome::fail(403, ErrorCodeRegistry::PLUGIN_OPERATION_FORBIDDEN, '只有超级管理员能安装和升级', [], $requestId);
        }
        if (PackageGate::compiled()) {
            return ApiOutcome::fail(403, $code, $system ? PackageGate::UPDATE_COMPILED_MESSAGE : PackageGate::COMPILED_MESSAGE, [], $requestId);
        }

        return ApiOutcome::fail(
            403,
            $code,
            ErrorText::detail($system ? 'system_update_web_unsupported' : 'package_web_unsupported'),
            [],
            $requestId,
        );
    }

    private function resolveDialect(): SqlDialect
    {
        if ($this->dialect === null) {
            $this->dialect = SqlDialect::fromConnection($this->connection);
        }

        return $this->dialect;
    }

    /** @return list<array<string, mixed>> */
    private function pluginItems(?string $code = null): array
    {
        $tasks = $this->connection->fetchAllKeyValue(
            'SELECT target_code, state FROM sand_system_lifecycle_request WHERE state IN (\'queued\', \'running\') ORDER BY id',
        );
        $items = [];
        foreach ($this->pluginRows($code) as $row) {
            $record = PluginRecord::fromArray(OrgSql::str($row['code']), $row);
            $installed = $record->state->isInstalled();
            $items[] = [
                'id' => $record->code,
                'code' => $record->code,
                'name' => $record->name,
                'version' => $record->version,
                'state' => $record->state->value,
                'state_version' => $record->stateVersion,
                'task_state' => $tasks[$record->code] ?? null,
                'rolled_back' => false,
                // 只有验签通过的包才登记签名人
                'signature_verified' => $record->publisherKeyId !== null,
                'description' => null,
                'provides' => $installed ? ['menus' => $this->menuLinks($record)] : null,
                'install_time' => $installed ? OrgSql::time($row['install_time'] ?? null) : null,
                'latest_version' => $record->version,
                'installed' => $installed,
                'upgrade_available' => false,
            ];
        }

        return $items;
    }

    /** @return list<PluginRecord> */
    private function pluginRecords(): array
    {
        return array_map(
            static fn (array $row): PluginRecord => PluginRecord::fromArray(OrgSql::str($row['code']), $row),
            $this->pluginRows(null),
        );
    }

    /** @return list<array<string, mixed>> */
    private function pluginRows(?string $code): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT code, name, version, state, state_version, publisher_key_id, install_time FROM sand_system_plugin'
            . ($code === null ? '' : ' WHERE code = ?') . ' ORDER BY code',
            $code === null ? [] : [$code],
        );
    }

    private function manifest(string $code): PluginManifest
    {
        $this->manifests ??= PluginManifestLoader::atDefault();

        return $this->manifests->load($code);
    }

    /**
     * 可直接打开的页面；没有声明菜单时按前端入口给出插件首页，无前端入口的插件没有可打开页面。
     *
     * @return list<array{title: string, url: string}>
     */
    private function menuLinks(PluginRecord $record): array
    {
        $manifest = $this->manifest($record->code);
        $links = [];
        foreach ($manifest->menus as $menu) {
            foreach ($menu->children === [] ? [$menu] : $menu->children as $page) {
                $links[] = ['title' => $page->title, 'url' => $page->path];
            }
        }

        return $links === [] && $manifest->frontendEntry !== null
            ? [['title' => $record->name, 'url' => '/plugin/' . $record->code]]
            : $links;
    }

    /**
     * 与侧栏节点使用同一套键名。
     *
     * @param list<PluginMenuEntry> $menus
     *
     * @return list<string>
     */
    private static function menuKeys(string $parent, array $menus): array
    {
        $keys = [$parent];
        foreach ($menus as $menu) {
            array_push($keys, ...self::menuKeys($parent . ':' . $menu->key, $menu->children));
        }

        return $keys;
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
        $running = $this->runningUpdate();

        return [
            'current_version' => $current,
            'latest_version' => null,
            'update_available' => false,
            'changes' => [],
            'bundled_plugins' => [],
            'checked_time' => null,
            'compiled' => PackageGate::compiled(),
            'package_ops_enabled' => false,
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
}
