<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\DeferredPluginRegistry;
use Sandadmin\Application\Plugin\PluginAssemblyInitializer;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Application\Stream\StreamSession;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Stream\StreamWriterInterface;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Infra\Log\RequestScope;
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
            return self::fromRegistry(
                $registry,
                null,
                PluginAssemblyInitializer::executionCatalog(),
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
            $resolvedPlugins = new DeferredPluginRegistry($registry);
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
            $principal ?? self::principal($connection),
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
        if ($this->executionCatalog instanceof PluginExecutionCatalog) {
            $pluginCode = $this->executionCatalog->pluginForHttp($method, $path, $handlerKey);
            if (is_string($pluginCode) && $scope->installedVersion($pluginCode) === null) {
                return self::response(ApiOutcome::fail(
                    403,
                    ErrorCodeRegistry::PLUGIN_DISABLED,
                    ErrorText::forCode(ErrorCodeRegistry::PLUGIN_DISABLED),
                    [],
                    $effectiveRequestId,
                ));
            }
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

    /** 当前冻结的执行登记表；仅路由与主体绑定数据，不是能力。 */
    public function frozenCatalog(): PluginExecutionCatalog
    {
        return $this->registry?->executionCatalog() ?? PluginExecutionCatalog::empty();
    }

    /**
     * 正式插件 SSE 开流入口：执行域取本注册表唯一实例，身份由 StreamSupervisor
     * 从认证上下文现场签发；调用方只能指定插件与写出端。
     */
    public function openPluginStream(
        StreamSupervisor $supervisor,
        string $pluginCode,
        StreamWriterInterface $writer,
    ): StreamSession {
        if (!$this->registry instanceof ConnectionRegistry) {
            throw new ConnectionAccessException('stream kernel is not bound to a connection registry');
        }
        $this->registry->resolveExecutionCatalog($this->executionCatalog);

        return $supervisor->openPlugin($pluginCode, $writer, $this->registry->resolvePluginScope($this->plugins));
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

    private static function principal(Connection $connection): PrincipalProvider
    {
        return PrincipalFactory::create($connection);
    }
}
