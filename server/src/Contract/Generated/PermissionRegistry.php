<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源哈希: sha256:438bec593a2c4282f6b18a7033322e9acea1a4ee028384d3bb04cc79ae7e9591
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

/**
 * 权限注册表：契约派生的权限码常量与展示树。
 * 判定面一律引用这里的常量，不再散落字符串字面量。
 */
final class PermissionRegistry
{
    public const AI_STUDIO_CLEAR = 'ai:studio:clear';
    public const AI_STUDIO_INDEX = 'ai:studio:index';
    public const MCP_DEV_ERRORS = 'mcp:dev:errors';
    public const MCP_DEV_GATE = 'mcp:dev:gate';
    public const MCP_DEV_PHPUNIT = 'mcp:dev:phpunit';
    public const MCP_DEV_ROUTES = 'mcp:dev:routes';
    public const OPS_CONFIG_TRANSFER_EXPORT = 'ops:config-transfer:export';
    public const OPS_CONFIG_TRANSFER_IMPORT = 'ops:config-transfer:import';
    public const OPS_CONFIG_TRANSFER_INDEX = 'ops:config-transfer:index';
    public const OPS_OPEN_PLATFORM_INDEX = 'ops:open-platform:index';
    public const OPS_OPEN_PLATFORM_ISSUE = 'ops:open-platform:issue';
    public const OPS_OPEN_PLATFORM_REVOKE = 'ops:open-platform:revoke';
    public const OPS_OPEN_PLATFORM_ROTATE = 'ops:open-platform:rotate';
    public const OPS_PLUGIN_ECOSYSTEM_DISABLE = 'ops:plugin-ecosystem:disable';
    public const OPS_PLUGIN_ECOSYSTEM_ENABLE = 'ops:plugin-ecosystem:enable';
    public const OPS_PLUGIN_ECOSYSTEM_INDEX = 'ops:plugin-ecosystem:index';
    public const OPS_TASK_CENTER_TASK_INDEX = 'ops:task-center:task:index';
    public const OPS_TASK_CENTER_TASK_RETRY = 'ops:task-center:task:retry';
    public const OPS_TASK_INDEX = 'ops:task:index';
    public const OPS_TASK_RETRY = 'ops:task:retry';
    public const ANNOUNCEMENT_CREATE = 'system:announcement:create';
    public const ANNOUNCEMENT_DELETE = 'system:announcement:delete';
    public const ANNOUNCEMENT_INDEX = 'system:announcement:index';
    public const ANNOUNCEMENT_PUBLISH = 'system:announcement:publish';
    public const ANNOUNCEMENT_REVOKE = 'system:announcement:revoke';
    public const ANNOUNCEMENT_UPDATE = 'system:announcement:update';
    public const AUDIT_LOG_INDEX = 'system:audit-log:index';
    public const CONFIG_CREATE = 'system:config:create';
    public const CONFIG_DELETE = 'system:config:delete';
    public const CONFIG_INDEX = 'system:config:index';
    public const CONFIG_UPDATE = 'system:config:update';
    public const DEPT_CREATE = 'system:dept:create';
    public const DEPT_DELETE = 'system:dept:delete';
    public const DEPT_INDEX = 'system:dept:index';
    public const DEPT_UPDATE = 'system:dept:update';
    public const DICT_CREATE = 'system:dict:create';
    public const DICT_DELETE = 'system:dict:delete';
    public const DICT_INDEX = 'system:dict:index';
    public const DICT_UPDATE = 'system:dict:update';
    public const FILE_CLEANUP = 'system:file:cleanup';
    public const FILE_DELETE = 'system:file:delete';
    public const FILE_INDEX = 'system:file:index';
    public const LOGIN_LOG_ALL = 'system:login-log:all';
    public const LOGIN_LOG_INDEX = 'system:login-log:index';
    public const MENU_CREATE = 'system:menu:create';
    public const MENU_DELETE = 'system:menu:delete';
    public const MENU_INDEX = 'system:menu:index';
    public const MENU_RESET = 'system:menu:reset';
    public const MENU_UPDATE = 'system:menu:update';
    public const MONITOR_INDEX = 'system:monitor:index';
    public const ONLINE_USER_INDEX = 'system:online-user:index';
    public const ORG_CREATE = 'system:org:create';
    public const ORG_DELETE = 'system:org:delete';
    public const ORG_INDEX = 'system:org:index';
    public const ORG_MEMBER_CREATE = 'system:org:member:create';
    public const ORG_MEMBER_DELETE = 'system:org:member:delete';
    public const ORG_MEMBER_INDEX = 'system:org:member:index';
    public const ORG_UPDATE = 'system:org:update';
    public const PLUGIN_INDEX = 'system:plugin:index';
    public const POST_CREATE = 'system:post:create';
    public const POST_DELETE = 'system:post:delete';
    public const POST_INDEX = 'system:post:index';
    public const POST_UPDATE = 'system:post:update';
    public const ROLE_CREATE = 'system:role:create';
    public const ROLE_DELETE = 'system:role:delete';
    public const ROLE_INDEX = 'system:role:index';
    public const ROLE_MEMBER_CREATE = 'system:role:member:create';
    public const ROLE_MEMBER_DELETE = 'system:role:member:delete';
    public const ROLE_MEMBER_INDEX = 'system:role:member:index';
    public const ROLE_PERMISSION_UPDATE = 'system:role:permission:update';
    public const ROLE_UPDATE = 'system:role:update';
    public const SETTINGS_INDEX = 'system:settings:index';
    public const SETTINGS_UPDATE = 'system:settings:update';
    public const TASK_INDEX = 'system:task:index';
    public const UPDATE_INDEX = 'system:update:index';
    public const USER_ASSIGN_ROLE = 'system:user:assign-role';
    public const USER_CREATE = 'system:user:create';
    public const USER_DELETE = 'system:user:delete';
    public const USER_EXPORT = 'system:user:export';
    public const USER_INDEX = 'system:user:index';
    public const USER_RESET_MFA = 'system:user:reset-mfa';
    public const USER_RESET_PASSWORD = 'system:user:reset-password';
    public const USER_UPDATE = 'system:user:update';

    public const SIDEBAR_USER = 'system:user';
    public const SIDEBAR_DEPT = 'system:dept';
    public const SIDEBAR_POST = 'system:post';
    public const SIDEBAR_ROLE = 'system:role';
    public const SIDEBAR_DICT = 'system:dict';
    public const SIDEBAR_ANNOUNCEMENT = 'system:announcement';
    public const SIDEBAR_MENU = 'system:menu';
    public const SIDEBAR_LOGIN_LOG = 'system:login-log';
    public const SIDEBAR_ONLINE_USER = 'system:online-user';
    public const SIDEBAR_AUDIT_LOG = 'system:audit-log';
    public const SIDEBAR_MONITOR = 'system:monitor';
    public const SIDEBAR_SETTINGS = 'system:settings';
    public const SIDEBAR_AI_STUDIO = 'ai:studio';
    public const SIDEBAR_OPS_CONFIG_TRANSFER = 'ops:config-transfer';
    public const SIDEBAR_OPS_TASK_CENTER = 'ops:task-center';
    public const SIDEBAR_OPS_OPEN_PLATFORM = 'ops:open-platform';
    public const SIDEBAR_OPS_PLUGIN_ECOSYSTEM = 'ops:plugin-ecosystem';
    public const SIDEBAR_PLUGIN = 'system:plugin';
    public const SIDEBAR_UPDATE = 'system:update';

    /** @var list<string> 契约声明的全部权限码 */
    public const CODES = ['ai:studio:clear', 'ai:studio:index', 'mcp:dev:errors', 'mcp:dev:gate', 'mcp:dev:phpunit', 'mcp:dev:routes', 'ops:config-transfer:export', 'ops:config-transfer:import', 'ops:config-transfer:index', 'ops:open-platform:index', 'ops:open-platform:issue', 'ops:open-platform:revoke', 'ops:open-platform:rotate', 'ops:plugin-ecosystem:disable', 'ops:plugin-ecosystem:enable', 'ops:plugin-ecosystem:index', 'ops:task-center:task:index', 'ops:task-center:task:retry', 'ops:task:index', 'ops:task:retry', 'system:announcement:create', 'system:announcement:delete', 'system:announcement:index', 'system:announcement:publish', 'system:announcement:revoke', 'system:announcement:update', 'system:audit-log:index', 'system:config:create', 'system:config:delete', 'system:config:index', 'system:config:update', 'system:dept:create', 'system:dept:delete', 'system:dept:index', 'system:dept:update', 'system:dict:create', 'system:dict:delete', 'system:dict:index', 'system:dict:update', 'system:file:cleanup', 'system:file:delete', 'system:file:index', 'system:login-log:all', 'system:login-log:index', 'system:menu:create', 'system:menu:delete', 'system:menu:index', 'system:menu:reset', 'system:menu:update', 'system:monitor:index', 'system:online-user:index', 'system:org:create', 'system:org:delete', 'system:org:index', 'system:org:member:create', 'system:org:member:delete', 'system:org:member:index', 'system:org:update', 'system:plugin:index', 'system:post:create', 'system:post:delete', 'system:post:index', 'system:post:update', 'system:role:create', 'system:role:delete', 'system:role:index', 'system:role:member:create', 'system:role:member:delete', 'system:role:member:index', 'system:role:permission:update', 'system:role:update', 'system:settings:index', 'system:settings:update', 'system:task:index', 'system:update:index', 'system:user:assign-role', 'system:user:create', 'system:user:delete', 'system:user:export', 'system:user:index', 'system:user:reset-mfa', 'system:user:reset-password', 'system:user:update'];

    /** @var list<string> 管理员高危码（顶掉 UserService::ADMIN_CODES） */
    public const ADMIN_CODES = ['system:user:create', 'system:user:update', 'system:user:reset-password', 'system:user:reset-mfa', 'system:user:assign-role', 'system:role:permission:update'];

    /** @var list<string> 侧栏菜单键（顶掉 MenuService 手写键） */
    public const MENU_KEYS = ['system:user', 'system:dept', 'system:post', 'system:role', 'system:dict', 'system:announcement', 'system:menu', 'system:login-log', 'system:online-user', 'system:audit-log', 'system:monitor', 'system:settings', 'ai:studio', 'ops:config-transfer', 'ops:task-center', 'ops:open-platform', 'ops:plugin-ecosystem', 'system:plugin', 'system:update'];

    /**
     * @var list<array{group_key: string, group_title: string, menu_key: string, title: string, actions: list<array{action: string, label: string}>}>
     *      角色配置权限树（顶掉 RoleService::MENUS）
     */
    public const TREE = [
        [
            'group_key' => 'org',
            'group_title' => '组织与用户',
            'menu_key' => 'system:org',
            'title' => '组织管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
                [
                    'action' => 'member:index',
                    'label' => '查看成员',
                ],
                [
                    'action' => 'member:create',
                    'label' => '添加成员',
                ],
                [
                    'action' => 'member:delete',
                    'label' => '移除成员',
                ],
            ],
        ],
        [
            'group_key' => 'org',
            'group_title' => '组织与用户',
            'menu_key' => 'system:user',
            'title' => '用户管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
                [
                    'action' => 'export',
                    'label' => '导出',
                ],
                [
                    'action' => 'reset-password',
                    'label' => '重置密码',
                ],
                [
                    'action' => 'reset-mfa',
                    'label' => '重置双因素',
                ],
                [
                    'action' => 'assign-role',
                    'label' => '分配角色',
                ],
            ],
        ],
        [
            'group_key' => 'org',
            'group_title' => '组织与用户',
            'menu_key' => 'system:dept',
            'title' => '部门管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
            ],
        ],
        [
            'group_key' => 'org',
            'group_title' => '组织与用户',
            'menu_key' => 'system:post',
            'title' => '岗位管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
            ],
        ],
        [
            'group_key' => 'org',
            'group_title' => '组织与用户',
            'menu_key' => 'system:role',
            'title' => '角色与权限',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
                [
                    'action' => 'permission:update',
                    'label' => '设置权限',
                ],
                [
                    'action' => 'member:index',
                    'label' => '查看成员',
                ],
                [
                    'action' => 'member:create',
                    'label' => '添加成员',
                ],
                [
                    'action' => 'member:delete',
                    'label' => '移除成员',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:login-log',
            'title' => '登录日志',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看本人',
                ],
                [
                    'action' => 'all',
                    'label' => '查看全部',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:online-user',
            'title' => '在线用户',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:audit-log',
            'title' => '操作审计',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:monitor',
            'title' => '服务监控',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:settings',
            'title' => '外观设置',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'update',
                    'label' => '保存',
                ],
            ],
        ],
        [
            'group_key' => 'ops',
            'group_title' => '运维治理',
            'menu_key' => 'ops:config-transfer',
            'title' => '配置导入导出',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'export',
                    'label' => '导出',
                ],
                [
                    'action' => 'import',
                    'label' => '导入',
                ],
            ],
        ],
        [
            'group_key' => 'ops',
            'group_title' => '运维治理',
            'menu_key' => 'ops:task-center',
            'title' => '任务队列与定时调度',
            'actions' => [
                [
                    'action' => 'task:index',
                    'label' => '查看',
                ],
                [
                    'action' => 'task:retry',
                    'label' => '死信重试',
                ],
            ],
        ],
        [
            'group_key' => 'ops',
            'group_title' => '运维治理',
            'menu_key' => 'ops:open-platform',
            'title' => '开放平台密钥与 Webhook',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'issue',
                    'label' => '签发密钥',
                ],
                [
                    'action' => 'rotate',
                    'label' => '轮换密钥',
                ],
                [
                    'action' => 'revoke',
                    'label' => '吊销密钥',
                ],
            ],
        ],
        [
            'group_key' => 'ops',
            'group_title' => '运维治理',
            'menu_key' => 'ops:plugin-ecosystem',
            'title' => '插件生态治理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'enable',
                    'label' => '启用',
                ],
                [
                    'action' => 'disable',
                    'label' => '停用',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:studio',
            'title' => 'SandAI 助手',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看与对话',
                ],
                [
                    'action' => 'clear',
                    'label' => '清理上下文',
                ],
            ],
        ],
        [
            'group_key' => 'system',
            'group_title' => '系统',
            'menu_key' => 'system:menu',
            'title' => '菜单管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
                [
                    'action' => 'reset',
                    'label' => '恢复默认',
                ],
            ],
        ],
        [
            'group_key' => 'data',
            'group_title' => '数据管理',
            'menu_key' => 'system:dict',
            'title' => '选项管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
            ],
        ],
        [
            'group_key' => 'data',
            'group_title' => '数据管理',
            'menu_key' => 'system:announcement',
            'title' => '公告管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '添加',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '删除',
                ],
                [
                    'action' => 'publish',
                    'label' => '发布',
                ],
                [
                    'action' => 'revoke',
                    'label' => '收回',
                ],
            ],
        ],
    ];

    /** @var list<array{key: string, title: string, icon: string, path: string}> 侧栏菜单定义 */
    public const SIDEBAR = [
        [
            'key' => 'system:user',
            'title' => '用户管理',
            'icon' => 'user',
            'path' => '/system/user',
        ],
        [
            'key' => 'system:dept',
            'title' => '部门管理',
            'icon' => 'dept',
            'path' => '/system/dept',
        ],
        [
            'key' => 'system:post',
            'title' => '岗位管理',
            'icon' => 'post',
            'path' => '/system/post',
        ],
        [
            'key' => 'system:role',
            'title' => '角色管理',
            'icon' => 'role',
            'path' => '/system/role',
        ],
        [
            'key' => 'system:dict',
            'title' => '选项管理',
            'icon' => 'dict',
            'path' => '/data/dict',
        ],
        [
            'key' => 'system:announcement',
            'title' => '公告管理',
            'icon' => 'notice',
            'path' => '/data/notice',
        ],
        [
            'key' => 'system:menu',
            'title' => '菜单管理',
            'icon' => 'menu',
            'path' => '/system/menu',
        ],
        [
            'key' => 'system:login-log',
            'title' => '登录日志',
            'icon' => 'list',
            'path' => '/system/login-log',
        ],
        [
            'key' => 'system:online-user',
            'title' => '在线用户',
            'icon' => 'user',
            'path' => '/system/online-users',
        ],
        [
            'key' => 'system:audit-log',
            'title' => '操作审计',
            'icon' => 'eye',
            'path' => '/system/audit-log',
        ],
        [
            'key' => 'system:monitor',
            'title' => '服务监控',
            'icon' => 'monitor',
            'path' => '/system/monitor',
        ],
        [
            'key' => 'system:settings',
            'title' => '外观设置',
            'icon' => 'setting',
            'path' => '/system/settings',
        ],
        [
            'key' => 'ai:studio',
            'title' => 'SandAI 助手',
            'icon' => 'ai',
            'path' => '/ai/studio',
        ],
        [
            'key' => 'ops:config-transfer',
            'title' => '配置导入导出',
            'icon' => 'swap',
            'path' => '/ops/config-transfer',
        ],
        [
            'key' => 'ops:task-center',
            'title' => '任务队列与定时调度',
            'icon' => 'clock',
            'path' => '/ops/task-center',
        ],
        [
            'key' => 'ops:open-platform',
            'title' => '开放平台密钥与 Webhook',
            'icon' => 'key',
            'path' => '/ops/open-platform',
        ],
        [
            'key' => 'ops:plugin-ecosystem',
            'title' => '插件生态治理',
            'icon' => 'layers',
            'path' => '/ops/plugin-ecosystem',
        ],
        [
            'key' => 'system:plugin',
            'title' => '插件管理',
            'icon' => 'plugin',
            'path' => '/system/plugins',
        ],
        [
            'key' => 'system:update',
            'title' => '系统更新',
            'icon' => 'refresh',
            'path' => '/system/update',
        ],
    ];

    /** @param list<string> $codes */
    public static function allDeclared(array $codes): bool
    {
        foreach ($codes as $code) {
            if (!in_array($code, self::CODES, true)) {
                return false;
            }
        }

        return true;
    }
}
