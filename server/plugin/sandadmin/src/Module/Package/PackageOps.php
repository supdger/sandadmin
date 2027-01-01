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
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/**
 * 插件与系统升级的网页入口。只提供查询；安装、升级、卸载只能走服务器命令行。
 * 网页没有消费者也没有操作级授权，任何构建和开关下都在读写数据库之前拒绝。
 * 官方目录里的条目只是名称和版本，没有可执行代码。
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

    public function __construct(private readonly Connection $connection)
    {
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
        if (!PackageGate::catalogVisible()) {
            return ApiOutcome::ok(['items' => []], $requestId);
        }

        return ApiOutcome::ok(['items' => $this->marketItems()], $requestId);
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function installed(string $requestId): array
    {
        if (!PackageGate::catalogVisible()) {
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
}
