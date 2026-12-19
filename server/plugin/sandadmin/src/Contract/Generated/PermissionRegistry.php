<?php

declare(strict_types=1);

// <contract-generated> 本文件由 tools/contract-build 生成，请勿手改；
// 改了会在契约一致性门禁（tools/contract-build --check）被打回。
// 源: contract/openapi.yaml
// 源: server/plugin/lvxu/contract/openapi.yaml
// 源哈希: sha256:a007125837b31e3071e5bfb287733f5ec500009c6fdaa245f81ec5e4f18316ef
// 生成器: contract-build v1

namespace Sandadmin\Contract\Generated;

/**
 * 权限注册表：契约派生的权限码常量与展示树。
 * 判定面一律引用这里的常量，不再散落字符串字面量。
 */
final class PermissionRegistry
{
    public const AI_AUDIT_INDEX = 'ai:audit:index';
    public const AI_CONVERSATION_CHAT = 'ai:conversation:chat';
    public const AI_CONVERSATION_CREATE = 'ai:conversation:create';
    public const AI_CONVERSATION_DELETE = 'ai:conversation:delete';
    public const AI_CONVERSATION_INDEX = 'ai:conversation:index';
    public const AI_CONVERSATION_UPDATE = 'ai:conversation:update';
    public const AI_HEALTH_INDEX = 'ai:health:index';
    public const AI_KNOWLEDGE_INDEX = 'ai:knowledge:index';
    public const AI_KNOWLEDGE_SEARCH = 'ai:knowledge:search';
    public const AI_ORG_INDEX = 'ai:org:index';
    public const AI_PROVIDER_CREATE = 'ai:provider:create';
    public const AI_PROVIDER_DELETE = 'ai:provider:delete';
    public const AI_PROVIDER_INDEX = 'ai:provider:index';
    public const AI_PROVIDER_TEST = 'ai:provider:test';
    public const AI_PROVIDER_UPDATE = 'ai:provider:update';
    public const AI_TASK_INDEX = 'ai:task:index';
    public const LVXU_ASSISTANT_CHAT = 'lvxu:assistant:chat';
    public const LVXU_CASE_CREATE = 'lvxu:case:create';
    public const LVXU_CASE_DELETE = 'lvxu:case:delete';
    public const LVXU_CASE_INDEX = 'lvxu:case:index';
    public const LVXU_CASE_UPDATE = 'lvxu:case:update';
    public const LVXU_KNOWLEDGE_CREATE = 'lvxu:knowledge:create';
    public const LVXU_KNOWLEDGE_SEARCH = 'lvxu:knowledge:search';
    public const MCP_DEV_ERRORS = 'mcp:dev:errors';
    public const MCP_DEV_GATE = 'mcp:dev:gate';
    public const MCP_DEV_PHPUNIT = 'mcp:dev:phpunit';
    public const MCP_DEV_ROUTES = 'mcp:dev:routes';
    public const ANNOUNCEMENT_CREATE = 'system:announcement:create';
    public const ANNOUNCEMENT_DELETE = 'system:announcement:delete';
    public const ANNOUNCEMENT_INDEX = 'system:announcement:index';
    public const ANNOUNCEMENT_PUBLISH = 'system:announcement:publish';
    public const ANNOUNCEMENT_REVOKE = 'system:announcement:revoke';
    public const ANNOUNCEMENT_UPDATE = 'system:announcement:update';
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
    public const MENU_CREATE = 'system:menu:create';
    public const MENU_DELETE = 'system:menu:delete';
    public const MENU_INDEX = 'system:menu:index';
    public const MENU_RESET = 'system:menu:reset';
    public const MENU_UPDATE = 'system:menu:update';
    public const PLUGIN_INDEX = 'system:plugin:index';
    public const POST_CREATE = 'system:post:create';
    public const POST_DELETE = 'system:post:delete';
    public const POST_INDEX = 'system:post:index';
    public const POST_UPDATE = 'system:post:update';
    public const ROLE_CREATE = 'system:role:create';
    public const ROLE_DELETE = 'system:role:delete';
    public const ROLE_INDEX = 'system:role:index';
    public const ROLE_PERMISSION_UPDATE = 'system:role:permission:update';
    public const ROLE_UPDATE = 'system:role:update';
    public const TASK_INDEX = 'system:task:index';
    public const UPDATE_INDEX = 'system:update:index';
    public const USER_ASSIGN_ROLE = 'system:user:assign-role';
    public const USER_CREATE = 'system:user:create';
    public const USER_DELETE = 'system:user:delete';
    public const USER_EXPORT = 'system:user:export';
    public const USER_INDEX = 'system:user:index';
    public const USER_RESET_PASSWORD = 'system:user:reset-password';
    public const USER_UPDATE = 'system:user:update';

    public const SIDEBAR_USER = 'system:user';
    public const SIDEBAR_DEPT = 'system:dept';
    public const SIDEBAR_POST = 'system:post';
    public const SIDEBAR_ROLE = 'system:role';
    public const SIDEBAR_DICT = 'system:dict';
    public const SIDEBAR_ANNOUNCEMENT = 'system:announcement';
    public const SIDEBAR_MENU = 'system:menu';
    public const SIDEBAR_PLUGIN = 'system:plugin';
    public const SIDEBAR_UPDATE = 'system:update';
    public const SIDEBAR_AI_CONVERSATION = 'ai:conversation';
    public const SIDEBAR_AI_PROVIDER = 'ai:provider';
    public const SIDEBAR_AI_KNOWLEDGE = 'ai:knowledge';

    /** @var list<string> 契约声明的全部权限码 */
    public const CODES = ['ai:audit:index', 'ai:conversation:chat', 'ai:conversation:create', 'ai:conversation:delete', 'ai:conversation:index', 'ai:conversation:update', 'ai:health:index', 'ai:knowledge:index', 'ai:knowledge:search', 'ai:org:index', 'ai:provider:create', 'ai:provider:delete', 'ai:provider:index', 'ai:provider:test', 'ai:provider:update', 'ai:task:index', 'lvxu:assistant:chat', 'lvxu:case:create', 'lvxu:case:delete', 'lvxu:case:index', 'lvxu:case:update', 'lvxu:knowledge:create', 'lvxu:knowledge:search', 'mcp:dev:errors', 'mcp:dev:gate', 'mcp:dev:phpunit', 'mcp:dev:routes', 'system:announcement:create', 'system:announcement:delete', 'system:announcement:index', 'system:announcement:publish', 'system:announcement:revoke', 'system:announcement:update', 'system:dept:create', 'system:dept:delete', 'system:dept:index', 'system:dept:update', 'system:dict:create', 'system:dict:delete', 'system:dict:index', 'system:dict:update', 'system:file:cleanup', 'system:file:delete', 'system:file:index', 'system:menu:create', 'system:menu:delete', 'system:menu:index', 'system:menu:reset', 'system:menu:update', 'system:plugin:index', 'system:post:create', 'system:post:delete', 'system:post:index', 'system:post:update', 'system:role:create', 'system:role:delete', 'system:role:index', 'system:role:permission:update', 'system:role:update', 'system:task:index', 'system:update:index', 'system:user:assign-role', 'system:user:create', 'system:user:delete', 'system:user:export', 'system:user:index', 'system:user:reset-password', 'system:user:update'];

    /** @var list<string> 管理员高危码（顶掉 UserService::ADMIN_CODES） */
    public const ADMIN_CODES = ['system:user:create', 'system:user:update', 'system:user:reset-password', 'system:user:assign-role', 'system:role:permission:update'];

    /** @var list<string> 侧栏菜单键（顶掉 MenuService 手写键） */
    public const MENU_KEYS = ['system:user', 'system:dept', 'system:post', 'system:role', 'system:dict', 'system:announcement', 'system:menu', 'system:plugin', 'system:update', 'ai:conversation', 'ai:provider', 'ai:knowledge'];

    /**
     * @var list<array{group_key: string, group_title: string, menu_key: string, title: string, actions: list<array{action: string, label: string}>}>
     *      角色配置权限树（顶掉 RoleService::MENUS）
     */
    public const TREE = [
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
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:provider',
            'title' => '模型供应商',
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
                    'action' => 'test',
                    'label' => '测试连接',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:conversation',
            'title' => 'AI 对话工作台',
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
                    'action' => 'chat',
                    'label' => '对话',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:health',
            'title' => 'AI 系统健康工具',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:audit',
            'title' => 'AI 审计摘要工具',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:task',
            'title' => 'AI 任务状态工具',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:org',
            'title' => 'AI 组织统计工具',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
            ],
        ],
        [
            'group_key' => 'ai',
            'group_title' => 'SandAI',
            'menu_key' => 'ai:knowledge',
            'title' => '知识库管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'search',
                    'label' => '检索',
                ],
            ],
        ],
        [
            'group_key' => 'lvxu',
            'group_title' => '律序',
            'menu_key' => 'lvxu:case',
            'title' => '案件管理',
            'actions' => [
                [
                    'action' => 'index',
                    'label' => '查看',
                ],
                [
                    'action' => 'create',
                    'label' => '新建',
                ],
                [
                    'action' => 'update',
                    'label' => '编辑',
                ],
                [
                    'action' => 'delete',
                    'label' => '归档',
                ],
            ],
        ],
        [
            'group_key' => 'lvxu',
            'group_title' => '律序',
            'menu_key' => 'lvxu:knowledge',
            'title' => '法规与案卷知识库',
            'actions' => [
                [
                    'action' => 'create',
                    'label' => '录入',
                ],
                [
                    'action' => 'search',
                    'label' => '检索',
                ],
            ],
        ],
        [
            'group_key' => 'lvxu',
            'group_title' => '律序',
            'menu_key' => 'lvxu:assistant',
            'title' => '案件助手',
            'actions' => [
                [
                    'action' => 'chat',
                    'label' => '对话',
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
        [
            'key' => 'ai:conversation',
            'title' => 'AI 对话工作台',
            'icon' => 'mail',
            'path' => '/ai/workbench',
        ],
        [
            'key' => 'ai:provider',
            'title' => '模型供应商',
            'icon' => 'setting',
            'path' => '/system/ai/providers',
        ],
        [
            'key' => 'ai:knowledge',
            'title' => '知识库管理',
            'icon' => 'book',
            'path' => '/ai/knowledge',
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
