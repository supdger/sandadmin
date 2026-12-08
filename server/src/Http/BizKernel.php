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

            return self::fromRegistry($registry);
        } catch (\Throwable $error) {
            error_log('业务运行时初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    public static function fromRegistry(ConnectionRegistry $registry, ?PluginRegistry $plugins = null): self
    {
        $connection = $registry->host();
        $resolvedPlugins = $plugins ?? new DbalPluginRegistry($connection);
        $registry->resolvePluginScope($resolvedPlugins);

        return self::fromConnection($connection, $registry, $resolvedPlugins);
    }

    public static function fromConnection(
        Connection $connection,
        ?ConnectionRegistry $registry = null,
        ?PluginRegistry $plugins = null,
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
        );
    }

    /**
     * HTTP 插件调度入口：由宿主内核直接绑定当前请求与插件主体，签发并在退出时自动吊销连接身份。
     * 不再向外暴露裸 PluginExecutionScope，防止外部任意自签令牌。
     *
     * @template T
     * @param callable(PluginConnectionIdentity, ConnectionRegistry): T $handler
     * @return T
     */
    public function dispatchPluginHttp(string $pluginCode, callable $handler, ?string $requestId = null): mixed
    {
        if (!$this->registry instanceof ConnectionRegistry) {
            throw new ConnectionAccessException('HTTP 调度内核未绑定连接注册表，不能签发插件连接身份');
        }
        $registry = $this->registry;
        $plugins = $this->plugins ?? new DbalPluginRegistry($this->connection);
        $scope = $registry->resolvePluginScope($plugins);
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
