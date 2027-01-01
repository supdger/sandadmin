<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Audit\AuditModuleOptions;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Bootstrap\PluginActivation;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Audit\AuditLogQueryService;
use Sandadmin\Module\Dict\DictService;
use Sandadmin\Module\Menu\MenuService;
use Sandadmin\Module\Org\DeptDeletion;
use Sandadmin\Module\Org\DeptRepository;
use Sandadmin\Module\Org\DeptService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\PostService;
use Sandadmin\Module\Org\RoleRepository;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Module\Org\UserRepository;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;
use Webman\Http\Request;
use Webman\Http\Response;

/** 一次请求里用的用户、部门、角色、岗位、选项服务。 */
final readonly class BizKernel
{
    public function __construct(
        public Connection $connection,
        public UserService $users,
        public DeptService $depts,
        public RoleService $roles,
        public PostService $posts,
        public DictService $dicts,
        public MenuService $menus,
        public AuditLogQueryService $auditLogs,
        public PrincipalProvider $principal,
        private ?ConnectionRegistry $registry = null,
        private ?PluginRegistry $plugins = null,
        private ?PluginExecutionCatalog $executionCatalog = null,
    ) {
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();
            if (!$registry instanceof ConnectionRegistry) {
                return null;
            }
            $fileConfig = config('plugin.sandadmin.file');

            return self::fromRegistry(
                $registry,
                null,
                PluginExecutionCatalog::fromDefaultFile(
                    PluginExecutionCatalog::resolveFileUsages(is_array($fileConfig) ? $fileConfig : []),
                ),
            );
        } catch (\Throwable $error) {
            error_log('业务运行时初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    public static function fromRegistry(
        ConnectionRegistry $registry,
        ?PluginRegistry $plugins = null,
        ?PluginExecutionCatalog $executionCatalog = null,
        ?PrincipalProvider $principal = null,
    ): self {
        $connection = $registry->host();
        $resolvedPlugins = $plugins;
        if ($resolvedPlugins === null && !$registry->hasPluginScope()) {
            $resolvedPlugins = new DbalPluginRegistry($connection);
        }
        $registry->resolvePluginScope($resolvedPlugins);

        return self::fromConnection($connection, $registry, $resolvedPlugins, $executionCatalog, $principal);
    }

    public static function fromConnection(
        Connection $connection,
        ?ConnectionRegistry $registry = null,
        ?PluginRegistry $plugins = null,
        ?PluginExecutionCatalog $executionCatalog = null,
        ?PrincipalProvider $principal = null,
    ): self {
        if ($registry instanceof ConnectionRegistry) {
            $executionCatalog = $registry->resolveExecutionCatalog($executionCatalog);
        }
        $audit = new OrgAudit($connection);
        $deletion = new DeptDeletion(
            $connection,
            new DeptRepository($connection),
            new UserRepository($connection),
            new RoleRepository($connection),
        );
        $keys = new OrgIdempotency(new ConnectionIdempotencyStore($connection));

        return new self(
            $connection,
            new UserService($connection, $audit, $keys),
            new DeptService($connection, $deletion, $audit, $keys),
            new RoleService($connection, $audit, $keys),
            new PostService($connection, $audit, $keys),
            new DictService($connection, $audit, $keys),
            new MenuService($connection, $audit, $keys),
            new AuditLogQueryService($connection, new AuditModuleOptions($connection)),
            $principal ?? self::principal($connection, $registry),
            $registry,
            $plugins,
            $executionCatalog,
        );
    }

    /**
     * HTTP 插件调度入口：method+path+handler 只是宿主生成路由表传入的登记数据；
     * 处理器反查、实例化与调用全部在插件执行域内部按冻结登记表完成，
     * 调用面没有任何可执行输入槽。
     */
    public function dispatchPluginHttp(
        string $method,
        string $path,
        string $handlerKey,
        Request $request,
        ?string $requestId = null,
    ): Response {
        if (!$this->registry instanceof ConnectionRegistry) {
            throw new ConnectionAccessException('HTTP dispatch kernel is not bound to a connection registry');
        }
        $registry = $this->registry;
        // 手工装配（未走 fromConnection）的内核在此补冻结：本地登记表只是候选，
        // 与已冻结内容不一致当场拒绝，执行域内部只认注册表里的冻结实例。
        $registry->resolveExecutionCatalog($this->executionCatalog);
        $scope = $registry->resolvePluginScope($this->plugins);
        $requestScope = new RequestScope();
        $boundRequest = $requestId !== null && $requestId !== '';
        $effectiveRequestId = is_string($requestId) && $requestId !== '' ? $requestId : '';
        try {
            $this->assertPluginHttpPermission($method, $path, $handlerKey, $request);
        } catch (OrgException $error) {
            return self::response(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $effectiveRequestId));
        }
        $pluginCode = null;
        if ($this->executionCatalog instanceof PluginExecutionCatalog) {
            $pluginCode = $this->executionCatalog->pluginForHttp($method, $path, $handlerKey);
            if (is_string($pluginCode) && $scope->enabledVersion($pluginCode) === null) {
                return self::response(ApiOutcome::fail(
                    403,
                    ErrorCodeRegistry::PLUGIN_DISABLED,
                    ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DISABLED),
                    [],
                    $effectiveRequestId,
                ));
            }
        }
        if (is_string($pluginCode) && !PluginActivation::isCurrentGeneration($pluginCode)) {
            return self::response(ApiOutcome::fail(
                409,
                ErrorCodeRegistry::ASSEMBLY_MISMATCH,
                ErrorText::forCode(ErrorCodeRegistry::ASSEMBLY_MISMATCH),
                [],
                $effectiveRequestId,
            ));
        }
        $registry->beginUse();
        if ($boundRequest) {
            $requestScope->bind($requestId);
        }
        $primaryError = null;
        try {
            return $scope->dispatchHttp($method, $path, $handlerKey, $request);
        } catch (\Throwable $error) {
            $primaryError = $error;
            throw $error;
        } finally {
            try {
                $registry->assertNoTransactions();
            } catch (\Throwable $cleanupError) {
                if (!$primaryError instanceof \Throwable) {
                    throw $cleanupError;
                }
            } finally {
                if ($boundRequest) {
                    $requestScope->clear();
                }
            }
        }
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private static function response(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    private function assertPluginHttpPermission(string $method, string $path, string $handlerKey, Request $request): void
    {
        if (!$this->executionCatalog instanceof PluginExecutionCatalog) {
            throw new ConnectionAccessException('HTTP dispatch kernel is not bound to a plugin execution catalog');
        }
        $permission = $this->executionCatalog->httpPermission($method, $path, $handlerKey);
        if ($permission === null) {
            throw new ConnectionAccessException('plugin HTTP route is not bound in the host execution catalog');
        }
        if ($permission['kind'] === 'public') {
            return;
        }
        $actor = $this->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }
        $allowed = match ($permission['kind']) {
            'authenticated' => true,
            'super' => $actor->isSuper,
            'single' => $actor->can($permission['codes'][0]),
            'any_of' => count(array_filter(
                $permission['codes'],
                static fn (string $code): bool => $actor->can($code),
            )) > 0,
            'all_of' => count(array_filter(
                $permission['codes'],
                static fn (string $code): bool => !$actor->can($code),
            )) === 0,
            default => false,
        };
        if (!$allowed) {
            throw OrgException::denied();
        }
    }

    private static function principal(Connection $connection, ?ConnectionRegistry $registry): PrincipalProvider
    {
        // 会话校验绑定主库物理会话（与写侧同一账本，不新增物理连接）；
        // 无注册表的手工装配退回业务连接自身。
        $strong = $registry instanceof ConnectionRegistry ? $registry->hostDatabase()->dbal() : null;

        return PrincipalFactory::create($connection, $strong);
    }
}
