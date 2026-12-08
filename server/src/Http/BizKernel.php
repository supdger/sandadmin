<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;
use Sandadmin\Infra\Db\Connection\PluginExecutionEntrypoint;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Dict\DictService;
use Sandadmin\Module\Menu\MenuService;
use Sandadmin\Module\Org\DeptDeletion;
use Sandadmin\Module\Org\DeptRepository;
use Sandadmin\Module\Org\DeptService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\PostService;
use Sandadmin\Module\Org\RoleRepository;
use Sandadmin\Module\Org\RoleService;
use Sandadmin\Module\Org\UserRepository;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Module\Package\DbalPluginRegistry;
use Sandadmin\Module\Package\PluginRegistry;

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

            return self::fromRegistry($registry, null, PluginExecutionCatalog::fromDefaultFile());
        } catch (\Throwable $error) {
            error_log('业务运行时初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    public static function fromRegistry(
        ConnectionRegistry $registry,
        ?PluginRegistry $plugins = null,
        ?PluginExecutionCatalog $executionCatalog = null,
    ): self {
        $connection = $registry->host();
        $resolvedPlugins = $plugins;
        if ($resolvedPlugins === null && !$registry->hasPluginScope()) {
            $resolvedPlugins = new DbalPluginRegistry($connection);
        }
        $registry->resolvePluginScope($resolvedPlugins);

        return self::fromConnection($connection, $registry, $resolvedPlugins, $executionCatalog);
    }

    public static function fromConnection(
        Connection $connection,
        ?ConnectionRegistry $registry = null,
        ?PluginRegistry $plugins = null,
        ?PluginExecutionCatalog $executionCatalog = null,
    ): self {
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
            self::principal($connection),
            $registry,
            $plugins,
            $executionCatalog,
        );
    }

    /**
     * HTTP 插件调度入口：插件主体只按宿主登记的 method+path+handler 路由绑定反查；
     * 当前路由真实回调必须与登记处理器完全一致，防止合法键被拿来包装换绑回调。
     *
     * @template T
     * @param mixed $handlerCallback Webman 路由对象持有的原始回调（闭包、数组或静态 callable 形态）
     * @param callable(PluginConnectionIdentity, ConnectionRegistry): T $work
     * @return T
     */
    public function dispatchPluginHttpRoute(
        string $method,
        string $path,
        string $handlerKey,
        mixed $handlerCallback,
        callable $work,
        ?string $requestId = null,
    ): mixed {
        $catalog = $this->executionCatalog ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForHttp($method, $path, $handlerKey);
        if ($pluginCode === null) {
            throw new ConnectionAccessException('插件 HTTP 路由未在宿主注册主体绑定，禁止进入执行上下文');
        }
        if (!$catalog->matchesHttpCallback($method, $path, $handlerKey, $handlerCallback)) {
            throw new ConnectionAccessException('插件 HTTP 路由回调与宿主注册处理器不一致，禁止进入执行上下文');
        }

        return $this->dispatchPluginExecution($pluginCode, PluginExecutionEntrypoint::Http, $work, $requestId);
    }

    /**
     * @template T
     * @param callable(PluginConnectionIdentity, ConnectionRegistry): T $handler
     * @return T
     */
    private function dispatchPluginExecution(
        string $pluginCode,
        PluginExecutionEntrypoint $entrypoint,
        callable $handler,
        ?string $requestId,
    ): mixed {
        if (!$this->registry instanceof ConnectionRegistry) {
            throw new ConnectionAccessException('HTTP 调度内核未绑定连接注册表，不能签发插件连接身份');
        }
        $registry = $this->registry;
        $scope = $registry->resolvePluginScope($this->plugins);
        $requestScope = new RequestScope();
        $boundRequest = $requestId !== null && $requestId !== '';
        $registry->beginUse();
        if ($boundRequest) {
            $requestScope->bind($requestId);
        }
        $primaryError = null;
        try {
            return $scope->dispatch(
                $pluginCode,
                $entrypoint,
                static function (PluginConnectionIdentity $identity) use ($handler, $registry): mixed {
                    $closure = $handler instanceof \Closure ? $handler : \Closure::fromCallable($handler);

                    return $closure->__invoke($identity, $registry);
                },
            );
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

    // 哨兵块里的身份实现只存在于开发构建，发布打包时整段剔除。
    private static function principal(Connection $connection): PrincipalProvider
    {
        // SAND-DEV-BEGIN
        if (class_exists(DevPrincipal::class)) {
            return new DevPrincipal($connection);
        }
        // SAND-DEV-END

        return new UnavailablePrincipalProvider();
    }
}
