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
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Route\Route;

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
     * HTTP 插件调度入口：method+path+handler 只是宿主生成路由表传入的登记数据；
     * 处理器解析、实例化与调用全部在此内部完成，调用面没有任何可执行输入槽。
     */
    public function dispatchPluginHttp(
        string $method,
        string $path,
        string $handlerKey,
        Request $request,
        ?string $requestId = null,
    ): Response {
        $catalog = $this->executionCatalog ?? PluginExecutionCatalog::empty();
        $pluginCode = $catalog->pluginForHttp($method, $path, $handlerKey);
        if ($pluginCode === null) {
            throw new ConnectionAccessException('插件 HTTP 路由未在宿主注册主体绑定，禁止进入执行上下文');
        }
        $parts = explode('::', $handlerKey, 2);
        if (count($parts) !== 2) {
            throw new ConnectionAccessException('插件 HTTP 登记处理器键形状非法');
        }
        [$class, $action] = $parts;
        if (!class_exists($class) || !method_exists($class, $action)) {
            throw new ConnectionAccessException('插件 HTTP 登记处理器不可解析');
        }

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
                PluginExecutionEntrypoint::Http,
                static function (PluginConnectionIdentity $identity) use ($class, $action, $request, $registry): Response {
                    return self::invokeHttpController($class, $action, $request, $identity, $registry);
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

    /**
     * 插件控制器动态解析的唯一落点。class/action 必须先完成登记键与存在性核验；
     * TypePHP 禁动态调用的例外只限这两行，不得扩散到业务代码。
     *
     * @param class-string $class
     */
    private static function invokeHttpController(
        string $class,
        string $action,
        Request $request,
        PluginConnectionIdentity $identity,
        ConnectionRegistry $registry,
    ): Response {
        $controller = new $class();
        $routeParams = [];
        // webman 的 route 属性文档漏标 null：手工构造或绕过管线时它确实尚未赋值。
        $properties = get_object_vars($request);
        $route = $properties['route'] ?? null;
        if ($route instanceof Route) {
            $params = $route->param();
            if (is_array($params)) {
                $routeParams = array_values($params);
            }
        }
        $response = $controller->$action($request, $identity, $registry, ...$routeParams);
        if (!$response instanceof Response) {
            throw new \RuntimeException('插件 HTTP 处理器必须返回 Response');
        }

        return $response;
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
