<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Symfony\Component\Yaml\Yaml;

/**
 * 单份契约文件（宿主 openapi.yaml 或插件片段）的解析与归一化。
 * 只负责把 YAML 结构收成统一形状；跨文件冲突在 ConflictCheck。
 *
 * @phpstan-type Operation array{
 *   method: string,
 *   path: string,
 *   operation_id: string,
 *   summary: string,
 *   description: string,
 *   tags: list<string>,
 *   handler: string,
 *   permission_kind: string,
 *   permission_codes: list<string>,
 *   error_codes: list<string>,
 *   sudo_required: bool,
 *   mcp: ?McpSpec,
 *   parameters: list<ParameterSpec>,
 *   source: string,
 * }
 * @phpstan-type McpSpec array{
 *   name: string, tier: string, title: string, description: string,
 *   permission: string, route: string, dev_only: bool,
 *   input: array<string, mixed>,
 * }
 * @phpstan-type ParameterSpec array{
 *   name: string, in: string, required: bool, schema: array<string, mixed>,
 * }
 * @phpstan-type ErrorEntry array{http_status: int, summary: string, common: bool, note: string, const_name: string}
 * @phpstan-type ConnectionSpec array{
 *   name: string,
 *   connections_per_process: int,
 *   ledger: string,
 *   outbox: string,
 *   outbox_relay: string,
 *   audit_sink: string,
 *   audit_records: string,
 * }
 * @phpstan-type TreeNode array{
 *   group_key: string, group_title: string, menu_key: string, title: string,
 *   actions: list<array{action: string, label: string}>,
 * }
 * @phpstan-type SidebarMenu array{key: string, title: string, icon: string, path: string}
 * @phpstan-type ParsedDoc array{
 *   operations: list<Operation>,
 *   errors: array<string, ErrorEntry>,
 *   permissions: array<string, string>,
 *   tree: list<TreeNode>,
 *   sidebar: list<SidebarMenu>,
 *   admin: list<string>,
 *   mcp_tools: list<McpSpec>,
 *   connections: list<ConnectionSpec>,
 *   problems: list<string>,
 * }
 */
final class ContractDoc
{
    private const PERMISSION_PATTERN = '/^[a-z][a-z0-9_]*(:[a-z0-9][a-z0-9_-]*)+$/';
    private const RESERVED_PERMISSIONS = ['public', 'authenticated', 'super'];
    private const MCP_TIERS = ['read', 'write', 'high_risk'];
    private const TOOL_NAME_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    private const ROUTE_METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options'];
    private const V1_PREFIX = '/api/admin/v1';
    // 宿主独占的存活探针前缀（3i HR5-a）：/health/live 不进 v1 业务面，
    // 只允许 host 契约在此前缀下声明，插件契约一律不许。
    private const HEALTH_PREFIX = '/health/';
    // MCP 是宿主独占的机器协议端点，不是 v1 资源面；只允许 host 契约声明这一条精确路径。
    private const MCP_PATH = '/api/admin/mcp';
    // 既有登录页仍走 legacy /api/auth 与个人偏好路径；它们只是迁移期兼容入口，
    // 只允许宿主契约声明，统一在服务端桥接到同一真实实现。
    private const LEGACY_AUTH_PREFIX = '/api/auth/';
    private const LEGACY_PREFERENCES_PATH = '/api/me/preferences';
    private const CONNECTION_NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';
    // 宿主连接键（config/database.php 的 default/pgsql/mysql）不许被插件命名连接占用
    private const HOST_CONNECTION_NAMES = ['default', 'pgsql', 'mysql'];
    private const CONNECTION_KEYS = [
        'name', 'connections_per_process', 'ledger',
        'outbox', 'outbox_relay', 'audit_sink', 'audit_records',
    ];

    /**
     * @param string $source 来源标签：'host' 或插件 app 名（如 sand-foo）
     * @return ParsedDoc
     */
    public static function parse(string $file, string $source): array
    {
        $problems = [];
        if (!is_file($file)) {
            $problems[] = "{$source}: 契约文件不存在 {$file}";
            return self::emptyDoc($problems);
        }
        try {
            $raw = Yaml::parseFile($file);
        } catch (\Throwable $error) {
            $problems[] = "{$source}: YAML 解析失败 " . $error->getMessage();
            return self::emptyDoc($problems);
        }
        if (!is_array($raw)) {
            $problems[] = "{$source}: 契约根节点不是 map";
            return self::emptyDoc($problems);
        }

        $errors = self::parseCatalog($raw['x-error-catalog'] ?? [], $source, $problems);
        $permissions = self::parseExtraPermissions($raw['x-permissions'] ?? [], $source, $problems);
        $tree = self::parseTree($raw['x-permission-tree'] ?? [], $source, $problems);
        $sidebar = self::parseSidebar($raw['x-sidebar-menus'] ?? [], $source, $problems);
        $admin = self::parseAdmin($raw['x-admin-permissions'] ?? [], $source, $problems);
        $operations = self::parsePaths($raw['paths'] ?? [], $source, $problems);
        $mcpTools = self::parseMcpTools($raw['x-mcp-tools'] ?? [], $source, $problems);
        $connections = self::parseConnections($raw['x-connections'] ?? [], $source, $problems);

        return [
            'operations' => $operations,
            'errors' => $errors,
            'permissions' => $permissions,
            'tree' => $tree,
            'sidebar' => $sidebar,
            'admin' => $admin,
            'mcp_tools' => $mcpTools,
            'connections' => $connections,
            'problems' => $problems,
        ];
    }

    /**
     * @param list<string> $problems
     * @return ParsedDoc
     */
    private static function emptyDoc(array $problems): array
    {
        return [
            'operations' => [], 'errors' => [], 'permissions' => [],
            'tree' => [], 'sidebar' => [], 'admin' => [], 'mcp_tools' => [],
            'connections' => [],
            'problems' => $problems,
        ];
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return array<string, ErrorEntry>
     */
    private static function parseCatalog(mixed $raw, string $source, array &$problems): array
    {
        $catalog = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-error-catalog 必须是 map";
            return $catalog;
        }
        foreach ($raw as $code => $entry) {
            $errorCode = (string) $code;
            if (!is_array($entry)) {
                $problems[] = "{$source}: 错误码 {$errorCode} 的条目不是 map";
                continue;
            }
            $status = $entry['http_status'] ?? null;
            if (!is_int($status) || $status < 400 || $status > 599) {
                $problems[] = "{$source}: 错误码 {$errorCode} 的 http_status 不是 4xx/5xx 整数";
                continue;
            }
            $summary = $entry['summary'] ?? '';
            if (!is_string($summary) || $summary === '') {
                $problems[] = "{$source}: 错误码 {$errorCode} 缺 summary";
                continue;
            }
            $constName = $entry['const'] ?? '';
            if ($constName !== ''
                && (!is_string($constName) || preg_match('/^[A-Z][A-Z0-9_]*$/', $constName) !== 1)
            ) {
                $shown = is_string($constName) ? $constName : gettype($constName);
                $problems[] = "{$source}: 错误码 {$errorCode} 的 const「{$shown}」不是大写蛇形常量名";
                $constName = '';
            }
            $catalog[$errorCode] = [
                'http_status' => $status,
                'summary' => $summary,
                'common' => ($entry['common'] ?? false) === true,
                'note' => is_string($entry['note'] ?? null) ? (string) $entry['note'] : '',
                // 常量短名声明：线上码值不变，PHP 常量名可按 4 词上限取短名；空串表示用码名
                'const_name' => $constName,
            ];
        }

        return $catalog;
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return array<string, string>
     */
    private static function parseExtraPermissions(mixed $raw, string $source, array &$problems): array
    {
        $map = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-permissions 必须是 list";
            return $map;
        }
        foreach ($raw as $index => $item) {
            if (!is_array($item) || !is_string($item['code'] ?? null)) {
                $problems[] = "{$source}: x-permissions[{$index}] 缺 code";
                continue;
            }
            $code = (string) $item['code'];
            if (!self::isPermissionCode($code)) {
                $problems[] = "{$source}: 权限码 {$code} 形状不合法";
                continue;
            }
            $map[$code] = is_string($item['title'] ?? null) ? (string) $item['title'] : $code;
        }

        return $map;
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<TreeNode>
     */
    private static function parseTree(mixed $raw, string $source, array &$problems): array
    {
        $tree = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-permission-tree 必须是 list";
            return $tree;
        }
        foreach ($raw as $index => $node) {
            if (!is_array($node)) {
                $problems[] = "{$source}: x-permission-tree[{$index}] 不是 map";
                continue;
            }
            $menuKey = $node['menu_key'] ?? '';
            $actions = $node['actions'] ?? [];
            if (!is_string($menuKey) || !is_array($actions)) {
                $problems[] = "{$source}: x-permission-tree[{$index}] 缺 menu_key/actions";
                continue;
            }
            $actionRows = [];
            foreach ($actions as $action) {
                if (!is_array($action) || !is_string($action['action'] ?? null) || !is_string($action['label'] ?? null)) {
                    $problems[] = "{$source}: {$menuKey} 的 actions 行缺 action/label";
                    continue;
                }
                $actionRows[] = ['action' => (string) $action['action'], 'label' => (string) $action['label']];
            }
            $tree[] = [
                'group_key' => is_string($node['group_key'] ?? null) ? (string) $node['group_key'] : 'misc',
                'group_title' => is_string($node['group_title'] ?? null) ? (string) $node['group_title'] : '',
                'menu_key' => $menuKey,
                'title' => is_string($node['title'] ?? null) ? (string) $node['title'] : $menuKey,
                'actions' => $actionRows,
            ];
        }

        return $tree;
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<SidebarMenu>
     */
    private static function parseSidebar(mixed $raw, string $source, array &$problems): array
    {
        $menus = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-sidebar-menus 必须是 list";
            return $menus;
        }
        foreach ($raw as $index => $item) {
            if (!is_array($item) || !is_string($item['key'] ?? null) || !is_string($item['title'] ?? null)) {
                $problems[] = "{$source}: x-sidebar-menus[{$index}] 缺 key/title";
                continue;
            }
            $menus[] = [
                'key' => (string) $item['key'],
                'title' => (string) $item['title'],
                'icon' => is_string($item['icon'] ?? null) ? (string) $item['icon'] : '',
                'path' => is_string($item['path'] ?? null) ? (string) $item['path'] : '',
            ];
        }

        return $menus;
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<string>
     */
    private static function parseAdmin(mixed $raw, string $source, array &$problems): array
    {
        $codes = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-admin-permissions 必须是 list";
            return $codes;
        }
        foreach ($raw as $code) {
            if (!is_string($code) || !self::isPermissionCode($code)) {
                $problems[] = "{$source}: x-admin-permissions 含非法码";
                continue;
            }
            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<Operation>
     */
    private static function parsePaths(mixed $raw, string $source, array &$problems): array
    {
        $operations = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: paths 必须是 map";
            return $operations;
        }
        foreach ($raw as $path => $item) {
            $routePath = (string) $path;
            $isHealthPath = $source === 'host' && str_starts_with($routePath, self::HEALTH_PREFIX);
            $isMcpPath = $source === 'host' && $routePath === self::MCP_PATH;
            $isLegacyPath = $source === 'host'
                && (str_starts_with($routePath, self::LEGACY_AUTH_PREFIX) || $routePath === self::LEGACY_PREFERENCES_PATH);
            if (!str_starts_with($routePath, self::V1_PREFIX) && !$isHealthPath && !$isMcpPath && !$isLegacyPath) {
                $problems[] = "{$source}: 路径 {$routePath} 不在许可的宿主/插件前缀下";
                continue;
            }
            if ($source !== 'host') {
                $pluginPrefix = self::V1_PREFIX . '/plugin/' . $source . '/';
                if (!str_starts_with($routePath, $pluginPrefix)) {
                    $problems[] = "{$source}: 路径 {$routePath} 必须落在 {$pluginPrefix} 命名空间下";
                    continue;
                }
            }
            if (!is_array($item)) {
                $problems[] = "{$source}: {$routePath} 的 path item 不是 map";
                continue;
            }
            foreach ($item as $method => $op) {
                $httpMethod = strtolower((string) $method);
                if (!in_array($httpMethod, self::ROUTE_METHODS, true)) {
                    $problems[] = "{$source}: {$routePath} 的 {$httpMethod} 不是 HTTP 方法";
                    continue;
                }
                if (!is_array($op)) {
                    $problems[] = "{$source}: {$httpMethod} {$routePath} 的 operation 不是 map";
                    continue;
                }
                $operations[] = self::parseOperation($op, $httpMethod, $routePath, $source, $problems);
            }
        }

        return $operations;
    }

    /**
     * @param array<mixed, mixed> $op
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return Operation
     */
    private static function parseOperation(array $op, string $method, string $path, string $source, array &$problems): array
    {
        $label = strtoupper($method) . ' ' . $path;
        $operationId = $op['operationId'] ?? '';
        if (!is_string($operationId) || $operationId === '') {
            $problems[] = "{$source}: {$label} 缺 operationId";
            $operationId = '';
        }
        $handler = $op['x-handler'] ?? '';
        if (!is_string($handler)) {
            $handler = '';
        }
        if ($handler === '') {
            $problems[] = "{$source}: {$label} 缺 x-handler";
        } elseif (!preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/', $handler)) {
            $problems[] = "{$source}: {$label} 的 x-handler「{$handler}」不是 Class::method 形状";
        }

        [$kind, $codes] = self::parsePermission($op['x-permission'] ?? null, $source, $label, $problems);

        $errorCodes = [];
        $rawCodes = $op['x-error-codes'] ?? [];
        if (!is_array($rawCodes)) {
            $problems[] = "{$source}: {$label} 的 x-error-codes 必须是 list";
        } else {
            foreach ($rawCodes as $code) {
                if (is_string($code)) {
                    $errorCodes[] = $code;
                } else {
                    $problems[] = "{$source}: {$label} 的 x-error-codes 含非字符串项";
                }
            }
        }

        $sudoRequired = false;
        if (array_key_exists('x-sudo', $op)) {
            if (is_bool($op['x-sudo'])) {
                $sudoRequired = $op['x-sudo'];
            } else {
                $problems[] = "{$source}: {$label} 的 x-sudo 必须是布尔值";
            }
        }
        if ($sudoRequired && in_array($kind, ['public', 'invalid'], true)) {
            $problems[] = "{$source}: {$label} 标了 x-sudo 就不能是 public/非法权限";
        }

        $mcp = null;
        if (isset($op['x-mcp'])) {
            $mcp = self::parseOpMcp($op['x-mcp'], $kind, $codes, $operationId, $path, $source, $label, $problems);
        }

        $parameters = [];
        $rawParams = $op['parameters'] ?? [];
        if (is_array($rawParams)) {
            foreach ($rawParams as $param) {
                if (!is_array($param) || !is_string($param['name'] ?? null) || !is_string($param['in'] ?? null)) {
                    $problems[] = "{$source}: {$label} 的 parameters 行缺 name/in";
                    continue;
                }
                $parameters[] = [
                    'name' => (string) $param['name'],
                    'in' => (string) $param['in'],
                    'required' => ($param['required'] ?? false) === true,
                    'schema' => self::schemaOf($param['schema'] ?? null),
                ];
            }
        }

        return [
            'method' => strtoupper($method),
            'path' => $path,
            'operation_id' => $operationId,
            'summary' => is_string($op['summary'] ?? null) ? (string) $op['summary'] : '',
            'description' => is_string($op['description'] ?? null) ? (string) $op['description'] : '',
            'tags' => self::stringList($op['tags'] ?? []),
            'handler' => $handler,
            'permission_kind' => $kind,
            'permission_codes' => $codes,
            'error_codes' => $errorCodes,
            'sudo_required' => $sudoRequired,
            'mcp' => $mcp,
            'parameters' => $parameters,
            'source' => $source,
        ];
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return array{0: string, 1: list<string>} [kind, codes]
     */
    private static function parsePermission(mixed $raw, string $source, string $label, array &$problems): array
    {
        if (is_string($raw)) {
            if (in_array($raw, self::RESERVED_PERMISSIONS, true)) {
                return [$raw, []];
            }
            if (self::isPermissionCode($raw)) {
                return ['single', [$raw]];
            }
            $problems[] = "{$source}: {$label} 的 x-permission「{$raw}」形状不合法";
            return ['invalid', []];
        }
        if (is_array($raw)) {
            $keys = array_keys($raw);
            $kind = in_array('any_of', $keys, true) ? 'any_of' : (in_array('all_of', $keys, true) ? 'all_of' : '');
            if ($kind === '' || !is_array($raw[$kind])) {
                $problems[] = "{$source}: {$label} 的 x-permission 复合形态只许 any_of/all_of";
                return ['invalid', []];
            }
            $codes = [];
            foreach ($raw[$kind] as $code) {
                if (!is_string($code) || !self::isPermissionCode($code)) {
                    $problems[] = "{$source}: {$label} 的 {$kind} 含非法码";
                    continue;
                }
                $codes[] = $code;
            }
            if (count($codes) < 2) {
                $problems[] = "{$source}: {$label} 的 {$kind} 少于两个码";
            }
            return [$kind, $codes];
        }
        $problems[] = "{$source}: {$label} 缺 x-permission";
        return ['invalid', []];
    }

    /**
     * @param list<string> $codes
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return McpSpec
     */
    private static function parseOpMcp(
        mixed $raw,
        string $kind,
        array $codes,
        string $operationId,
        string $path,
        string $source,
        string $label,
        array &$problems,
    ): array {
        if (!is_array($raw)) {
            $problems[] = "{$source}: {$label} 的 x-mcp 必须是 map";
            $raw = [];
        }
        $tier = $raw['tier'] ?? '';
        if (!is_string($tier) || !in_array($tier, self::MCP_TIERS, true)) {
            $problems[] = "{$source}: {$label} 的 x-mcp.tier 必须是 read/write/high_risk";
            $tier = 'read';
        }
        $name = $raw['name'] ?? '';
        if (!is_string($name) || !preg_match(self::TOOL_NAME_PATTERN, $name)) {
            $problems[] = "{$source}: {$label} 的 x-mcp.name 缺失或形状不合法";
            $name = '';
        }
        $permission = $raw['permission'] ?? '';
        if (!is_string($permission) || $permission === '') {
            if ($kind === 'single' && $codes !== []) {
                $permission = $codes[0];
            } else {
                $problems[] = "{$source}: {$label} 的 x-mcp.permission 缺失且接口权限不是单码，无法派生";
                $permission = '';
            }
        } elseif (!self::isPermissionCode($permission)) {
            $problems[] = "{$source}: {$label} 的 x-mcp.permission「{$permission}」形状不合法";
        }
        $input = self::schemaOf($raw['input'] ?? null);
        if ($input === []) {
            $input = ['type' => 'object', 'properties' => []];
        }
        $input = self::injectIdempotency($input, $tier, $source, $label, $problems);

        return [
            'name' => $name,
            'tier' => $tier,
            'title' => is_string($raw['title'] ?? null) ? (string) $raw['title'] : $operationId,
            'description' => is_string($raw['description'] ?? null) ? (string) $raw['description'] : '',
            'permission' => $permission,
            'route' => $path,
            'dev_only' => false,
            'input' => $input,
        ];
    }

    /**
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<McpSpec>
     */
    private static function parseMcpTools(mixed $raw, string $source, array &$problems): array
    {
        $tools = [];
        if (!is_array($raw)) {
            $problems[] = "{$source}: x-mcp-tools 必须是 list";
            return $tools;
        }
        foreach ($raw as $index => $item) {
            if (!is_array($item)) {
                $problems[] = "{$source}: x-mcp-tools[{$index}] 不是 map";
                continue;
            }
            $name = $item['name'] ?? '';
            if (!is_string($name) || !preg_match(self::TOOL_NAME_PATTERN, $name)) {
                $problems[] = "{$source}: x-mcp-tools[{$index}] name 缺失或形状不合法";
                continue;
            }
            $tier = $item['tier'] ?? '';
            if (!is_string($tier) || !in_array($tier, self::MCP_TIERS, true)) {
                $problems[] = "{$source}: 工具 {$name} 的 tier 必须是 read/write/high_risk";
                continue;
            }
            $permission = $item['permission'] ?? '';
            if (!is_string($permission) || !self::isPermissionCode($permission)) {
                $problems[] = "{$source}: 工具 {$name} 的 permission 缺失或形状不合法";
                continue;
            }
            $devOnly = ($item['dev_only'] ?? false) === true;
            if (!$devOnly) {
                // 顶层独立工具不绑接口，只有 dev 链有存在理由；生产面工具必须挂 operation。
                $problems[] = "{$source}: 独立工具 {$name} 必须声明 dev_only: true";
            }
            $input = self::schemaOf($item['input'] ?? null);
            if ($input === []) {
                $input = ['type' => 'object', 'properties' => []];
            }
            $input = self::injectIdempotency($input, $tier, $source, $name, $problems);
            $tools[] = [
                'name' => $name,
                'tier' => $tier,
                'title' => is_string($item['title'] ?? null) ? (string) $item['title'] : $name,
                'description' => is_string($item['description'] ?? null) ? (string) $item['description'] : '',
                'permission' => $permission,
                'route' => '',
                'dev_only' => $devOnly,
                'input' => $input,
            ];
        }

        return $tools;
    }

    /**
     * 插件命名连接声明（x-connections）。每条连接按 M-05 四规则校验：
     * 账本记在本连接的库（ledger: per_connection）、outbox 随业务库且 relay
     * 按连接拉取、审计经队列异步落内核且调用记录留在本库、每进程占用连接数
     * 必写（连接预算 = 进程数 ×（宿主连接数 + 命名连接数）的输入）。
     * 不声明命名连接的插件写空段或不写，不触发校验。
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return list<ConnectionSpec>
     */
    private static function parseConnections(mixed $raw, string $source, array &$problems): array
    {
        $specs = [];
        if ($source === 'host') {
            // 宿主连接预算固定（J-4），命名连接声明只对插件有意义
            if (is_array($raw) && $raw !== []) {
                $problems[] = "{$source}: x-connections 是插件命名连接声明，宿主契约不允许出现";
            }

            return $specs;
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $problems[] = "{$source}: x-connections 必须是 list";
            return $specs;
        }

        $seen = [];
        foreach ($raw as $index => $item) {
            if (!is_array($item)) {
                $problems[] = "{$source}: x-connections[{$index}] 不是 map";
                continue;
            }
            $name = is_string($item['name'] ?? null) ? (string) $item['name'] : '';
            $label = $name !== '' ? "命名连接 {$name}" : "x-connections[{$index}]";

            $spec = [
                'name' => $name,
                'connections_per_process' => 0,
                'ledger' => '',
                'outbox' => '',
                'outbox_relay' => '',
                'audit_sink' => '',
                'audit_records' => '',
            ];

            if ($name === '' || preg_match(self::CONNECTION_NAME_PATTERN, $name) !== 1) {
                $problems[] = "{$source}: {$label} 的 name 缺失或不是小写蛇形";
            } elseif (in_array($name, self::HOST_CONNECTION_NAMES, true)) {
                $problems[] = "{$source}: {$label} 占用宿主连接名（default/pgsql/mysql 保留）";
            } elseif (isset($seen[$name])) {
                $problems[] = "{$source}: {$label} 重复声明";
            } else {
                $seen[$name] = true;
            }

            $unknown = array_diff(array_map('strval', array_keys($item)), self::CONNECTION_KEYS);
            if ($unknown !== []) {
                $problems[] = "{$source}: {$label} 含未识别键：" . implode('、', $unknown);
            }

            $spec['connections_per_process'] = self::expectPerProcess($item, $source, $label, $problems);
            $spec['ledger'] = self::expectFixed($item, 'ledger', ['per_connection'], $source, $label, $problems);
            $spec['outbox'] = self::expectFixed($item, 'outbox', ['business_database', 'none'], $source, $label, $problems);
            $spec['outbox_relay'] = self::expectPeer(
                $item, 'outbox', $spec['outbox'], 'business_database', 'outbox_relay', 'per_connection',
                $source, $label, $problems,
            );
            $spec['audit_sink'] = self::expectFixed($item, 'audit_sink', ['kernel_async', 'none'], $source, $label, $problems);
            $spec['audit_records'] = self::expectPeer(
                $item, 'audit_sink', $spec['audit_sink'], 'kernel_async', 'audit_records', 'local',
                $source, $label, $problems,
            );

            $specs[] = $spec;
        }

        return $specs;
    }

    /**
     * @param array<mixed, mixed> $item
     * @param list<string> $problems
     * @param-out list<string> $problems
     */
    private static function expectPerProcess(array $item, string $source, string $label, array &$problems): int
    {
        $value = $item['connections_per_process'] ?? null;
        if (!is_int($value) || $value < 1) {
            $problems[] = "{$source}: {$label} 的 connections_per_process 必须是 ≥1 的整数（连接预算输入）";
            return 0;
        }

        return $value;
    }

    /**
     * 枚举值字段：必填且只允许 $allowed 里的字面量。
     * @param array<mixed, mixed> $item
     * @param list<string> $allowed
     * @param list<string> $problems
     * @param-out list<string> $problems
     */
    private static function expectFixed(
        array $item,
        string $key,
        array $allowed,
        string $source,
        string $label,
        array &$problems,
    ): string {
        $value = $item[$key] ?? null;
        if (!is_string($value) || !in_array($value, $allowed, true)) {
            $problems[] = "{$source}: {$label} 的 {$key} 必须声明为 " . implode(' 或 ', $allowed);
            return '';
        }

        return $value;
    }

    /**
     * 条件伴随字段：主字段取 $trigger 时必填且固定为 $expected，取 none 时不许出现。
     * @param array<mixed, mixed> $item
     * @param list<string> $problems
     * @param-out list<string> $problems
     */
    private static function expectPeer(
        array $item,
        string $mainKey,
        string $mainValue,
        string $trigger,
        string $peerKey,
        string $expected,
        string $source,
        string $label,
        array &$problems,
    ): string {
        $present = array_key_exists($peerKey, $item);
        if ($mainValue === 'none') {
            if ($present) {
                $problems[] = "{$source}: {$label} 的 {$mainKey} 为 none 时不许声明 {$peerKey}";
            }

            return '';
        }
        if ($mainValue === $trigger) {
            $value = $item[$peerKey] ?? null;
            if ($value !== $expected) {
                $problems[] = "{$source}: {$label} 的 {$mainKey} 为 {$trigger} 时 {$peerKey} 必须声明为 {$expected}";
                return '';
            }

            return $expected;
        }

        return '';
    }

    /**
     * write/high_risk 档自动注入 idempotency_key（必填）与 dry_run（可选）；
     * 作者手写同名字段但形状不一致算冲突，一致则原样保留。
     * @param array<string, mixed> $input
     * @param list<string> $problems
     * @param-out list<string> $problems
     * @return array<string, mixed>
     */
    private static function injectIdempotency(array $input, string $tier, string $source, string $label, array &$problems): array
    {
        if ($tier === 'read') {
            return $input;
        }
        // 注入形状与代码侧装配层既有手写 schema 逐键一致，保证线报文不变。
        $keySpec = ['type' => 'string'];
        $drySpec = ['type' => 'boolean'];
        $input['type'] = 'object';
        $properties = is_array($input['properties'] ?? null) ? $input['properties'] : [];
        if (isset($properties['idempotency_key']) && $properties['idempotency_key'] !== $keySpec) {
            $problems[] = "{$source}: {$label} 手写 idempotency_key 与注入形状不一致";
        }
        $properties['idempotency_key'] = $keySpec;
        if (isset($properties['dry_run']) && $properties['dry_run'] !== $drySpec) {
            $problems[] = "{$source}: {$label} 手写 dry_run 与注入形状不一致";
        }
        $properties['dry_run'] = $drySpec;
        $input['properties'] = $properties;
        $required = is_array($input['required'] ?? null) ? array_values(array_filter($input['required'], 'is_string')) : [];
        if (!in_array('idempotency_key', $required, true)) {
            $required[] = 'idempotency_key';
        }
        $input['required'] = $required;

        return $input;
    }

    /**
     * YAML 解析出的 map 键宽化为 mixed；schema 语义上只收字符串键。
     * @return array<string, mixed>
     */
    private static function schemaOf(mixed $value): array
    {
        $normalized = [];
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $normalized[$key] = $item;
                }
            }
        }

        return $normalized;
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $list = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list;
    }

    public static function isPermissionCode(string $code): bool
    {
        return preg_match(self::PERMISSION_PATTERN, $code) === 1;
    }
}
