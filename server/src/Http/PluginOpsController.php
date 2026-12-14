<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\Ecosystem\CompatibilityMatrix;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifest;
use Sandadmin\Domain\Plugin\Ecosystem\SandPluginManifestValidator;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleException;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleRecord;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleState;
use Sandadmin\Domain\Plugin\Lifecycle\PluginLifecycleStateException;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Plugin\Lifecycle\DbalStateStore;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Package\Lifecycle\PluginHookDispatcher;
use Sandadmin\Module\Package\Lifecycle\PluginLifecycleService;
use support\Request;
use support\Response;
use Throwable;

/** 插件生态只读与生产允许范围内的启停接口。 */
final class PluginOpsController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function installed(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:plugin-ecosystem:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $orgKey = $this->orgKey();
            $total = OrgSql::int($kernel->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_plugin WHERE state = ?',
                ['installed'],
            ));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT p.code, p.name, p.version, p.update_time, l.state AS lifecycle_state, l.update_time AS lifecycle_update_time FROM sand_system_plugin p LEFT JOIN sand_system_plugin_lifecycle l ON l.plugin_code = p.code AND l.org_key = ? WHERE p.state = ? ORDER BY p.code LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
                [$orgKey, 'installed'],
            );
            $manifests = $this->manifests($rows);
            $dependents = $this->dependents($manifests);
            $items = [];
            foreach ($rows as $row) {
                $code = OrgSql::str($row['code'] ?? null);
                $manifest = $manifests[$code] ?? null;
                $items[] = $this->pluginItem($row, $manifest, $dependents[$code] ?? []);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function dependencyMatrix(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:plugin-ecosystem:index');
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT code, name, version, host_constraint, update_time FROM sand_system_plugin WHERE state = ? ORDER BY code',
                ['installed'],
            );
            $manifests = $this->manifests($rows);
            $compatibility = CompatibilityMatrix::current(SqlDialect::fromConnection($kernel->connection)->isMysql() ? 'mysql' : 'pgsql');
            $items = [];
            foreach ($rows as $row) {
                $code = OrgSql::str($row['code'] ?? null);
                $manifest = $manifests[$code] ?? null;
                $problems = $manifest instanceof SandPluginManifest ? $compatibility->check($manifest) : [ErrorText::detail('plugin_manifest_missing')];
                $items[] = [
                    'code' => $code,
                    'requires_host' => $manifest instanceof SandPluginManifest ? $manifest->kernelConstraint : OrgSql::str($row['host_constraint'] ?? null),
                    'requires_php' => $manifest instanceof SandPluginManifest ? $manifest->phpConstraint : '>=8.4',
                    'dependencies' => $manifest instanceof SandPluginManifest ? $manifest->requires : (object) [],
                    'compatible' => $problems === [],
                    'problems' => $problems,
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function enable(Request $request, string $code): Response
    {
        return $this->changeState($request, $code, true);
    }

    public function disable(Request $request, string $code): Response
    {
        return $this->changeState($request, $code, false);
    }

    private function changeState(Request $request, string $code, bool $enable): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($code, $enable): array {
            $this->requirePermission($kernel, $request, $enable ? 'ops:plugin-ecosystem:enable' : 'ops:plugin-ecosystem:disable');
            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $code) !== 1) {
                throw OrgException::invalid(['code' => [ErrorText::detail('field_invalid')]]);
            }
            $row = $kernel->connection->fetchAssociative(
                'SELECT code, name, version, update_time FROM sand_system_plugin WHERE code = ? AND state = ?',
                [$code, 'installed'],
            );
            if (!is_array($row)) {
                throw OrgException::pluginNotFound();
            }
            $orgKey = $this->orgKey();
            $store = new DbalStateStore($kernel->connection);
            if ($store->find($orgKey, $code) === null) {
                $store->save(new PluginLifecycleRecord($orgKey, $code, PluginLifecycleState::Installed, OrgSql::str($row['version'] ?? null)));
            }
            $service = new PluginLifecycleService($store, new PluginHookDispatcher());
            try {
                if ($enable) {
                    $service->enable($orgKey, $code);
                } else {
                    $service->disable($orgKey, $code);
                }
            } catch (PluginLifecycleStateException|PluginLifecycleException $error) {
                throw OrgException::pluginStateInvalid($error->getMessage(), $error);
            }
            $fresh = $kernel->connection->fetchAssociative(
                'SELECT p.code, p.name, p.version, p.update_time, l.state AS lifecycle_state, l.update_time AS lifecycle_update_time FROM sand_system_plugin p LEFT JOIN sand_system_plugin_lifecycle l ON l.plugin_code = p.code AND l.org_key = ? WHERE p.code = ? AND p.state = ?',
                [$orgKey, $code, 'installed'],
            );
            $manifest = is_array($fresh) ? $this->manifest($code, OrgSql::str($fresh['version'] ?? null)) : null;

            return ApiOutcome::ok(is_array($fresh) ? $this->pluginItem($fresh, $manifest, []) : [], $requestId);
        });
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $dependents
     * @return array<string, mixed>
     */
    private function pluginItem(array $row, ?SandPluginManifest $manifest, array $dependents): array
    {
        $rawState = is_string($row['lifecycle_state'] ?? null) ? $row['lifecycle_state'] : 'installed';
        $time = is_string($row['lifecycle_update_time'] ?? null) ? $row['lifecycle_update_time'] : null;
        if ($time === null) {
            $time = is_string($row['update_time'] ?? null) ? $row['update_time'] : null;
        }

        return [
            'code' => OrgSql::str($row['code'] ?? null),
            'name' => OrgSql::str($row['name'] ?? null),
            'version' => OrgSql::str($row['version'] ?? null),
            'state' => in_array($rawState, ['installed', 'enabled', 'disabled', 'upgrading'], true) ? $rawState : 'failed',
            'dependencies' => $manifest instanceof SandPluginManifest ? $manifest->requires : (object) [],
            'dependents' => $dependents,
            'lifecycle_message' => null,
            'update_time' => $this->time($time),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, SandPluginManifest>
     */
    private function manifests(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $code = OrgSql::str($row['code'] ?? null);
            $manifest = $this->manifest($code, OrgSql::str($row['version'] ?? null));
            if ($manifest instanceof SandPluginManifest) {
                $out[$code] = $manifest;
            }
        }

        return $out;
    }

    private function manifest(string $code, string $version): ?SandPluginManifest
    {
        $path = dirname(__DIR__, 2) . '/plugin/' . $code . '/sand-plugin.json';
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $parsed = SandPluginManifestValidator::parse($raw);
        $manifest = $parsed['manifest'];

        return $manifest instanceof SandPluginManifest && $manifest->app === $code && $manifest->version === $version ? $manifest : null;
    }

    /**
     * @param array<string, SandPluginManifest> $manifests
     * @return array<string, list<string>>
     */
    private function dependents(array $manifests): array
    {
        $out = [];
        foreach ($manifests as $code => $manifest) {
            foreach (array_keys($manifest->requires) as $dependency) {
                if (!isset($out[$dependency])) {
                    $out[$dependency] = [];
                }
                if (!in_array($code, $out[$dependency], true)) {
                    $out[$dependency][] = $code;
                }
            }
        }
        foreach ($out as $codes) {
            sort($codes);
        }

        return $out;
    }

    private function time(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($raw))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return null;
        }
    }

    private function orgKey(): string
    {
        return (new OrgContextStore())->requireCurrent()->org()->shardKey();
    }

    private function actor(BizKernel $kernel, Request $request): OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }

        return $actor;
    }

    private function requirePermission(BizKernel $kernel, Request $request, string $permission): OrgActor
    {
        $actor = $this->actor($kernel, $request);
        if (!$actor->can($permission)) {
            throw OrgException::denied();
        }

        return $actor;
    }

    /** @return array{int, int} */
    private function pageQuery(Request $request): array
    {
        $page = is_numeric($request->get('page')) ? max(1, (int) $request->get('page')) : 1;
        $size = is_numeric($request->get('page_size')) ? (int) $request->get('page_size') : 20;

        return [$page, min(100, max(1, $size))];
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('PluginOpsController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
