<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\ConnectionRegistry;
use Sandadmin\Infra\Db\DatabaseUse;
use Sandadmin\Infra\Db\DbalConnection;
use Sandadmin\Infra\Db\RoutedDatabase;
use Sandadmin\Infra\Db\RoutingDialect;
use Sandadmin\Infra\Db\WriteStickiness;
use Sandadmin\Infra\Plugin\PluginDatabase;
use Sandadmin\Infra\Idempotency\ConnectionIdempotencyStore;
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
        private readonly ?ConnectionRegistry $connections = null,
    ) {
    }

    public static function fromWebman(): ?self
    {
        if (!function_exists('config')) {
            return null;
        }
        $database = config('database.connections.pgsql');
        if (!is_array($database)) {
            return null;
        }
        try {
            $connection = DbalConnection::connection($database);
            $registry = ConnectionRegistry::fromWebman();

            return self::fromConnection($connection, $registry);
        } catch (\Throwable $error) {
            error_log('业务运行时初始化失败 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
    }

    public static function fromConnection(Connection $connection, ?ConnectionRegistry $registry = null): self
    {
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
            new DictService($connection, $audit, $keys, self::stickiness($connection, $registry)),
            new MenuService($connection, $audit, $keys),
            self::principal($connection),
            $registry,
        );
    }


    public function beginDatabaseUse(): DatabaseUse
    {
        return $this->connections instanceof ConnectionRegistry ? $this->connections->beginUse() : DatabaseUse::begin(null);
    }

    public function hostRouting(): ?RoutedDatabase
    {
        return $this->connections instanceof ConnectionRegistry ? $this->connections->host() : null;
    }

    /** 插件 SDK 命名连接统一由内核注册表签发身份并注入。 */
    public function pluginDatabase(string $plugin, string $name): PluginDatabase
    {
        if (!$this->connections instanceof ConnectionRegistry) {
            throw new \RuntimeException('插件命名连接注册表不可用');
        }

        return $this->connections->pluginDatabase($plugin, $name);
    }

    /** 授权、会话、RBAC 与权限范围读取固定写主。 */
    public function authzConnection(DatabaseUse $use): Connection
    {
        if ($this->connections instanceof ConnectionRegistry) {
            return $this->connections->host()->forAuthz($use);
        }

        return $this->connection;
    }

    private static function stickiness(Connection $connection, ?ConnectionRegistry $registry): ?WriteStickiness
    {
        if (!$registry instanceof ConnectionRegistry) {
            return null;
        }
        $definition = $registry->definitions()['host'] ?? null;
        if (!$definition instanceof \Sandadmin\Infra\Db\ConnectionDefinition || !$definition->hasReplica()) {
            return null;
        }

        return new WriteStickiness(
            $connection,
            RoutingDialect::fromDriver($definition->driver),
            $registry->deploymentDomain(),
            'host',
            $definition->stickySeconds,
            'sand_system_db_sticky',
        );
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
