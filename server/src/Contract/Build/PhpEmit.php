<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\SourceHash;

/**
 * PHP 侧产物发射：路由表、插件路由清单、三张注册表、插件自身路由表、
 * 测试骨架与错误文案语言包。所有产物头部统一带 <contract-generated> 标记与源哈希，
 * --check 逐字节比对，人改产物会被门禁打回。
 *
 * @phpstan-import-type Operation from ContractDoc
 * @phpstan-import-type McpSpec from ContractDoc
 * @phpstan-import-type ErrorEntry from ContractDoc
 * @phpstan-import-type ParsedDoc from ContractDoc
 * @phpstan-import-type TreeNode from ContractDoc
 * @phpstan-import-type SidebarMenu from ContractDoc
 */
final class PhpEmit
{
    // J-4 写死值：宿主每进程连接预算 = DBAL 主从 + think-orm 主从
    private const HOST_PER_PROCESS = 4;

    /**
     * 连接预算清单（JSON）：J-4 公式「进程数 ×（宿主连接数 + 命名连接数）」的
     * 每进程侧输入。插件声明 x-connections 变化时本文件漂移，容量评审按
     * plugin_per_process 重算连接账，门禁逐字节比对防漏跑收集。
     * @param list<array{plugin: string, name: string, connections_per_process: int}> $connections
     * @param list<string> $sourceLabels
     */
    public static function emitConnectionBudget(array $connections, array $sourceLabels, string $sourceHash): string
    {
        $pluginPerProcess = 0;
        foreach ($connections as $conn) {
            $pluginPerProcess += $conn['connections_per_process'];
        }
        $manifest = [
            '_comment' => SourceHash::headerLines($sourceLabels, $sourceHash),
            'formula' => 'total = processes × (host_per_process + plugin_per_process)',
            'host_per_process' => self::HOST_PER_PROCESS,
            'plugin_per_process' => $pluginPerProcess,
            'total_per_process' => self::HOST_PER_PROCESS + $pluginPerProcess,
            'connections' => $connections,
        ];
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('连接预算清单 JSON 编码失败');
        }

        return $encoded . "\n";
    }

    /**
     * 宿主路由表：只收 host 来源的 operation，按契约文档顺序发射。
     * 注册顺序即契约顺序（path 书写顺序、path 内方法书写顺序）。
     * @param list<Operation> $operations
     * @param list<string> $sourceLabels
     */
    public static function emitRoutes(array $operations, array $sourceLabels, string $sourceHash): string
    {
        $uses = [];
        foreach ($operations as $op) {
            if ($op['handler'] === '') {
                continue;
            }
            [$class] = explode('::', $op['handler'], 2);
            $uses[$class] = true;
        }
        $classes = array_keys($uses);
        sort($classes);

        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        foreach ($classes as $class) {
            $lines[] = 'use ' . $class . ';';
        }
        $hasSudoRoute = false;
        $hasSessionRoute = false;
        foreach ($operations as $op) {
            if ($op['sudo_required']) {
                $hasSudoRoute = true;
            }
            if (self::requiresSessionAuthentication($op)) {
                $hasSessionRoute = true;
            }
        }
        if ($hasSessionRoute) {
            $lines[] = 'use Sandadmin\\Http\\Middleware\\AuthMiddleware;';
        }
        if ($hasSudoRoute) {
            $lines[] = 'use Sandadmin\\Http\\Middleware\\SudoMiddleware;';
        }
        $lines[] = 'use Webman\Route;';
        $lines[] = '';
        $lines[] = '// Config::loadFromDir 会按 *.php 误包本表（只排除基名 route.php）：';
        $lines[] = '// 那时无 FastRoute collector，直接注册会致命。装载标记只由';
        $lines[] = '// config/route.php 在 Route::load 回调内定义，缺席即返回空数组、';
        $lines[] = '// 无害并入配置树。';
        $lines[] = "if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {";
        $lines[] = '    return [];';
        $lines[] = '}';
        $lines[] = '';
        foreach ($operations as $op) {
            [$class, $method] = explode('::', $op['handler'], 2);
            $basename = self::classBasename($class);
            $verb = strtolower($op['method']);
            $route = "Route::{$verb}('{$op['path']}', [{$basename}::class, '{$method}'])";
            $middleware = [];
            if (self::requiresSessionAuthentication($op)) {
                $middleware[] = 'AuthMiddleware::class';
            }
            if ($op['sudo_required']) {
                $middleware[] = 'SudoMiddleware::class';
            }
            if ($middleware !== []) {
                $route .= '->middleware([' . implode(', ', $middleware) . '])';
            }
            $lines[] = $route . ';';
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 插件路由入口清单（JSON）：bootstrap 与启动守卫 json_decode 读 routes 字段，
     * 不再扫 plugin/ 全目录。条目是 Route::load 实际加载的入口文件
     * （相对 server base_path）；契约插件的入口是生成的薄壳 route.php。
     * 清单刻意用 JSON 而不是 PHP return 形态：装载点 require 变量路径
     * 会被 TypePHP 门禁判动态加载，纯数据文件不需要任何豁免。
     * _comment 逐行嵌入与其他产物相同的头行，parseHeader 的正则照样命中。
     * @param list<string> $entries
     * @param list<array{plugin: string, method: string, path: string, handler: string}> $bindings
     * @param list<string> $sourceLabels
     */
    public static function emitPluginRoutes(array $entries, array $bindings, array $sourceLabels, string $sourceHash): string
    {
        $manifest = [
            '_comment' => SourceHash::headerLines($sourceLabels, $sourceHash),
            'routes' => $entries,
            'bindings' => $bindings,
        ];
        $encoded = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('插件路由清单 JSON 编码失败');
        }

        return $encoded . "\n";
    }

    /**
     * 插件 HTTP 静态执行器。每个登记处理器在生成代码里显式 new、显式调用，
     * 宿主运行期不存在动态类实例化或动态方法调用。
     * @param list<array{plugin: string, method: string, path: string, handler: string}> $bindings
     * @param list<string> $sourceLabels
     */
    public static function emitPluginHttpInvoker(array $bindings, array $sourceLabels, string $sourceHash): string
    {
        $handlers = [];
        foreach ($bindings as $binding) {
            $handler = $binding['handler'];
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*::[A-Za-z_][A-Za-z0-9_]*$/', $handler) !== 1) {
                throw new \RuntimeException('插件 HTTP 处理器键不是可静态生成的类方法：' . $handler);
            }
            $handlers[$handler] = true;
        }
        ksort($handlers);

        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'namespace Sandadmin\Contract\Generated;';
        $lines[] = '';
        $lines[] = 'use Sandadmin\Application\Plugin\PluginHttpInvokerInterface;';
        $lines[] = 'use Sandadmin\Infra\Db\Connection\ConnectionAccessException;';
        $lines[] = 'use Sandadmin\Infra\Db\Connection\ConnectionRegistry;';
        $lines[] = 'use Sandadmin\Infra\Db\Connection\PluginConnectionIdentity;';
        $lines[] = 'use Webman\Http\Request;';
        $lines[] = 'use Webman\Http\Response;';
        $lines[] = '';
        $lines[] = '/** 契约产物静态执行器：只覆盖生成时登记过的插件 HTTP 处理器。 */';
        $lines[] = 'final class PluginHttpInvoker implements PluginHttpInvokerInterface';
        $lines[] = '{';
        $lines[] = '    /** @param list<mixed> $routeParams */';
        $lines[] = '    public function invoke(';
        $lines[] = '        string $handlerKey,';
        $lines[] = '        Request $request,';
        $lines[] = '        PluginConnectionIdentity $identity,';
        $lines[] = '        ConnectionRegistry $registry,';
        $lines[] = '        array $routeParams,';
        $lines[] = '    ): Response {';
        $lines[] = '        switch ($handlerKey) {';
        foreach (array_keys($handlers) as $handler) {
            [$class, $method] = explode('::', $handler, 2);
            $lines[] = '            case ' . var_export($handler, true) . ':';
            $lines[] = '                return self::response((new ' . chr(92) . $class . '())->' . $method . '($request, $identity, $registry, ...$routeParams));';
        }
        $lines[] = '            default:';
        $lines[] = "                throw new ConnectionAccessException('插件 HTTP 处理器未纳入契约静态执行器');";
        $lines[] = '        }';
        $lines[] = '    }';
        if ($handlers !== []) {
            $lines[] = '';
            $lines[] = '    private static function response(mixed $response): Response';
            $lines[] = '    {';
            $lines[] = '        if (!$response instanceof Response) {';
            $lines[] = "            throw new \RuntimeException('插件 HTTP 处理器必须返回 Response');";
            $lines[] = '        }';
            $lines[] = '';
            $lines[] = '        return $response;';
            $lines[] = '    }';
        }
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 插件自身路由表（写进 <插件包>/config/route.generated.php）。
     * 不裸注册插件控制器数组：包装闭包只携带登记数据，执行体由宿主内核内部解析。
     * @param list<Operation> $operations 单插件的 operation
     * @param list<string> $sourceLabels
     */
    public static function emitPluginRouteTable(array $operations, array $sourceLabels, string $sourceHash): string
    {
        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'use Sandadmin\\Http\\PluginHttpEntry;';
        $lines[] = 'use Webman\\Route;';
        $lines[] = '';
        $lines[] = '// Config::loadFromDir 会按 *.php 误包本表（只排除基名 route.php）：';
        $lines[] = '// 那时无 FastRoute collector，直接注册会致命。装载标记只由';
        $lines[] = '// config/route.php 在 Route::load 回调内定义，缺席即返回空数组、';
        $lines[] = '// 无害并入配置树。';
        $lines[] = "if (!defined('SAND_CONTRACT_ROUTE_LOAD')) {";
        $lines[] = '    return [];';
        $lines[] = '}';
        $lines[] = '';
        foreach ($operations as $op) {
            $verb = strtolower($op['method']);
            $lines[] = 'Route::' . $verb . '(' . var_export($op['path'], true)
                . ', PluginHttpEntry::callback(' . var_export($op['method'], true)
                . ', ' . var_export($op['path'], true)
                . ', ' . var_export($op['handler'], true) . '));';
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 插件路由薄壳：Route::load 只认 config/route.php，
     * 契约插件由这层薄壳转发到生成的路由表，并关掉本插件的
     * /app/<插件>/ 默认路由（webman 把路径里的连字符归一掉，
     * disableDefaultRoute 实参也只收 [a-zA-Z0-9_]，连字符会静默
     * 失效，所以一律发去连字符后的插件名）。
     * @param list<string> $sourceLabels
     */
    public static function emitPluginRouteShell(string $app, array $sourceLabels, string $sourceHash): string
    {
        $pluginName = str_replace('-', '', $app);
        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'use Webman\Route;';
        $lines[] = '';
        $lines[] = "require __DIR__ . '/route.generated.php';";
        $lines[] = '';
        $lines[] = 'Route::disableDefaultRoute(' . var_export($pluginName, true) . ');';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 路由元数据注册表：公开/登录/权限要求与路由表同源于契约。
     * 中间件在路由分发前只能靠它判定公开面，禁止另写路径前缀清单。
     *
     * @param list<Operation> $operations
     * @param list<string> $sourceLabels
     */
    public static function emitRouteMetadata(array $operations, array $sourceLabels, string $sourceHash): string
    {
        $rows = [];
        foreach ($operations as $op) {
            $rows[] = [
                'method' => $op['method'],
                'path' => $op['path'],
                'operation_id' => $op['operation_id'],
                'permission_kind' => $op['permission_kind'],
                'permission_codes' => $op['permission_codes'],
            ];
        }

        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'namespace Sandadmin\\Contract\\Generated;';
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * 路由元数据注册表：与 route.generated.php 同一份契约源。';
        $lines[] = ' * 查找在路由分发前完成；{} 参数段按单段通配匹配，不执行控制器。';
        $lines[] = ' */';
        $lines[] = 'final class RouteMetadataRegistry';
        $lines[] = '{';
        $lines[] = '    /** @var list<array{method: string, path: string, operation_id: string, permission_kind: string, permission_codes: list<string>}> */';
        $lines[] = '    public const OPERATIONS = ' . self::exportValue($rows, 1) . ';';
        $lines[] = '';
        $lines[] = '    /**';
        $lines[] = '     * @return array{method: string, path: string, operation_id: string, permission_kind: string, permission_codes: list<string>}|null';
        $lines[] = '     */';
        $lines[] = '    public static function find(string $method, string $path): ?array';
        $lines[] = '    {';
        $lines[] = '        $method = strtoupper($method);';
        $lines[] = '        foreach (self::OPERATIONS as $operation) {';
        $lines[] = '            if ($operation[\'method\'] === $method && self::pathMatches($operation[\'path\'], $path)) {';
        $lines[] = '                return $operation;';
        $lines[] = '            }';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return null;';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    private static function pathMatches(string $pattern, string $path): bool';
        $lines[] = '    {';
        $lines[] = '        if ($pattern === $path) {';
        $lines[] = '            return true;';
        $lines[] = '        }';
        $lines[] = '        $expected = explode(\'/\', trim($pattern, \'/\'));';
        $lines[] = '        $actual = explode(\'/\', trim($path, \'/\'));';
        $lines[] = '        if (count($expected) !== count($actual)) {';
        $lines[] = '            return false;';
        $lines[] = '        }';
        $lines[] = '        foreach ($expected as $index => $segment) {';
        $lines[] = '            $isParameter = str_starts_with($segment, \'{\') && str_ends_with($segment, \'}\');';
        $lines[] = '            if ($isParameter && ($actual[$index] ?? \'\') !== \'\') {';
        $lines[] = '                continue;';
        $lines[] = '            }';
        $lines[] = '            if (($actual[$index] ?? null) !== $segment) {';
        $lines[] = '                return false;';
        $lines[] = '            }';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return true;';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $permissions code => title（已排序）
     * @param list<TreeNode> $tree
     * @param list<string> $adminCodes
     * @param list<SidebarMenu> $sidebar
     * @param list<string> $sourceLabels
     */
    public static function emitPermissionRegistry(
        array $permissions,
        array $tree,
        array $adminCodes,
        array $sidebar,
        array $sourceLabels,
        string $sourceHash,
    ): string {
        $consts = [];
        foreach (array_keys($permissions) as $code) {
            $name = self::permissionConst($code);
            $consts[] = "    public const {$name} = " . var_export($code, true) . ';';
        }
        $menuConsts = [];
        $menuKeys = [];
        foreach ($sidebar as $menu) {
            $name = self::menuConst($menu['key']);
            $menuConsts[] = "    public const {$name} = " . var_export($menu['key'], true) . ';';
            $menuKeys[] = $menu['key'];
        }

        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'namespace Sandadmin\Contract\Generated;';
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * 权限注册表：契约派生的权限码常量与展示树。';
        $lines[] = ' * 判定面一律引用这里的常量，不再散落字符串字面量。';
        $lines[] = ' */';
        $lines[] = 'final class PermissionRegistry';
        $lines[] = '{';
        $lines = array_merge($lines, $consts);
        if ($menuConsts !== []) {
            $lines[] = '';
            $lines = array_merge($lines, $menuConsts);
        }
        $lines[] = '';
        $lines[] = '    /** @var list<string> 契约声明的全部权限码 */';
        $lines[] = '    public const CODES = ' . self::inlineList(array_keys($permissions)) . ';';
        $lines[] = '';
        $lines[] = '    /** @var list<string> 管理员高危码（顶掉 UserService::ADMIN_CODES） */';
        $lines[] = '    public const ADMIN_CODES = ' . self::inlineList($adminCodes) . ';';
        $lines[] = '';
        $lines[] = '    /** @var list<string> 侧栏菜单键（顶掉 MenuService 手写键） */';
        $lines[] = '    public const MENU_KEYS = ' . self::inlineList($menuKeys) . ';';
        $lines[] = '';
        $lines[] = '    /**';
        $lines[] = '     * @var list<array{group_key: string, group_title: string, menu_key: string, title: string, actions: list<array{action: string, label: string}>}>';
        $lines[] = '     *      角色配置权限树（顶掉 RoleService::MENUS）';
        $lines[] = '     */';
        $lines[] = '    public const TREE = ' . self::exportValue($tree, 1) . ';';
        $lines[] = '';
        $lines[] = '    /** @var list<array{key: string, title: string, icon: string, path: string}> 侧栏菜单定义 */';
        $lines[] = '    public const SIDEBAR = ' . self::exportValue($sidebar, 1) . ';';
        $lines[] = '';
        $lines[] = '    /** @param list<string> $codes */';
        $lines[] = '    public static function allDeclared(array $codes): bool';
        $lines[] = '    {';
        $lines[] = "        foreach (\$codes as \$code) {";
        $lines[] = '            if (!in_array($code, self::CODES, true)) {';
        $lines[] = '                return false;';
        $lines[] = '            }';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return true;';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, ErrorEntry> $catalog
     * @param list<string> $sourceLabels
     */
    public static function emitErrorRegistry(array $catalog, array $sourceLabels, string $sourceHash): string
    {
        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'namespace Sandadmin\Contract\Generated;';
        $lines[] = '';
        $lines[] = '/** 错误码注册表：码常量、HTTP 状态映射、全集清单。 */';
        $lines[] = 'final class ErrorCodeRegistry';
        $lines[] = '{';
        $lines[] = "    /** 成功码：成功信封固定返回 code=OK */";
        $lines[] = "    public const OK = 'OK';";
        $lines[] = '';
        $usedNames = [];
        foreach ($catalog as $code => $entry) {
            $name = $entry['const_name'] !== '' ? $entry['const_name'] : $code;
            if (isset($usedNames[$name])) {
                throw new \RuntimeException("错误码常量名冲突：{$name} 被 {$usedNames[$name]} 与 {$code} 同时声明");
            }
            $usedNames[$name] = $code;
            if ($name !== $code) {
                $lines[] = '    /** 线上错误码为 ' . $code . '，常量名按 4 词上限取短名 */';
            }
            $lines[] = '    public const ' . $name . ' = ' . var_export($code, true) . ';';
        }
        $lines[] = '';
        $lines[] = '    /** @var array<string, int> code => HTTP 状态 */';
        $statusMap = [];
        foreach ($catalog as $code => $entry) {
            $statusMap[$code] = $entry['http_status'];
        }
        $lines[] = '    public const HTTP_STATUS = ' . self::exportValue($statusMap, 1) . ';';
        $lines[] = '';
        $lines[] = '    /** @var list<string> 契约声明的全部错误码 */';
        $lines[] = '    public const ALL = ' . self::inlineList(array_keys($catalog)) . ';';
        $lines[] = '';
        $messageKeys = [];
        foreach ($catalog as $code => $entry) {
            $messageKeys[$code] = self::errorMessageKey($code);
        }
        $lines[] = '    /** @var array<string, string> code => zh_CN/error.php 里的文案 key */';
        $lines[] = '    public const MESSAGE_KEYS = ' . self::exportValue($messageKeys, 1) . ';';
        $lines[] = '';
        $common = [];
        foreach ($catalog as $code => $entry) {
            if ($entry['common']) {
                $common[] = $code;
            }
        }
        $lines[] = '    /** @var list<string> 通用码：接口不必逐个声明 */';
        $lines[] = '    public const COMMON = ' . self::inlineList($common) . ';';
        $lines[] = '';
        $lines[] = '    public static function httpStatus(string $code): int';
        $lines[] = '    {';
        $lines[] = '        return self::HTTP_STATUS[$code] ?? 500;';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    public static function isDeclared(string $code): bool';
        $lines[] = '    {';
        $lines[] = '        return in_array($code, self::ALL, true);';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    public static function messageKey(string $code): string';
        $lines[] = '    {';
        $lines[] = '        return self::MESSAGE_KEYS[$code] ?? strtolower($code);';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * 错误码默认文案的 zh_CN 语言包。key 与 ErrorCodeRegistry::MESSAGE_KEYS
     * 对齐；文案取契约 summary，避免接口契约和语言包两处手抄同一句。
     * @param array<string, ErrorEntry> $catalog
     * @param list<string> $sourceLabels
     */
    public static function emitErrorTranslations(array $catalog, array $sourceLabels, string $sourceHash): string
    {
        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = '// 错误码默认文案（domain=error）。key 是错误码小写蛇形。';
        $lines[] = 'return [';
        foreach ($catalog as $code => $entry) {
            $lines[] = '    ' . var_export(self::errorMessageKey($code), true) . ' => ' . var_export($entry['summary'], true) . ',';
        }
        $lines[] = '];';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param list<McpSpec> $tools
     * @param list<string> $sourceLabels
     */
    public static function emitMcpRegistry(array $tools, array $sourceLabels, string $sourceHash): string
    {
        $lines = ['<?php', '', 'declare(strict_types=1);', ''];
        foreach (SourceHash::headerLines($sourceLabels, $sourceHash) as $line) {
            $lines[] = '// ' . $line;
        }
        $lines[] = '';
        $lines[] = 'namespace Sandadmin\Contract\Generated;';
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * MCP 工具注册表：与 ToolSpec 同形状的机械规格清单。';
        $lines[] = ' * runner 不进注册表，留在代码侧装配。';
        $lines[] = ' * 用静态方法而非 const：类常量不能含 stdClass，';
        $lines[] = ' * 而 JSON Schema 的 properties 空集在 PHP 侧必须是对象。';
        $lines[] = ' */';
        $lines[] = 'final class McpToolRegistry';
        $lines[] = '{';
        $lines[] = '    /**';
        $lines[] = '     * @return list<array{name: string, title: string, description: string, tier: string, permission: string, route: string, dev_only: bool, input: array<string, mixed>}>';
        $lines[] = '     */';
        $lines[] = '    public static function specs(): array';
        $lines[] = '    {';
        $lines[] = '        return [';
        foreach ($tools as $tool) {
            $lines[] = '            [';
            $lines[] = '                \'name\' => ' . var_export($tool['name'], true) . ',';
            $lines[] = '                \'title\' => ' . var_export($tool['title'], true) . ',';
            $lines[] = '                \'description\' => ' . var_export($tool['description'], true) . ',';
            $lines[] = '                \'tier\' => ' . var_export($tool['tier'], true) . ',';
            $lines[] = '                \'permission\' => ' . var_export($tool['permission'], true) . ',';
            $lines[] = '                \'route\' => ' . var_export($tool['route'], true) . ',';
            $lines[] = '                \'dev_only\' => ' . ($tool['dev_only'] ? 'true' : 'false') . ',';
            $lines[] = '                \'input\' => ' . self::exportSchema($tool['input'], 4) . ',';
            $lines[] = '            ],';
        }
        $lines[] = '        ];';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    /** @return array<string, string> 工具名 => 权限码 */';
        $lines[] = '    public static function permissions(): array';
        $lines[] = '    {';
        $lines[] = '        $map = [];';
        $lines[] = '        foreach (self::specs() as $spec) {';
        $lines[] = '            $map[$spec[\'name\']] = $spec[\'permission\'];';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return $map;';
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @param list<string> $values */
    private static function inlineList(array $values): string
    {
        $items = [];
        foreach ($values as $value) {
            $items[] = var_export($value, true);
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * 短语法导出；空数组在 properties 位上由 exportSchema 处理成 stdClass。
     * @return string
     */
    public static function exportValue(mixed $value, int $level = 0): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return var_export($value, true);
        }
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $indent = str_repeat('    ', $level);
        $inner = str_repeat('    ', $level + 1);
        $sequential = array_is_list($value);
        $parts = [];
        foreach ($value as $key => $item) {
            $line = $sequential ? '' : self::exportKey($key) . ' => ';
            $parts[] = $inner . $line . self::exportValue($item, $level + 1) . ',';
        }

        return "[\n" . implode("\n", $parts) . "\n{$indent}]";
    }

    /**
     * JSON Schema 导出：properties 为空集时发成 new \stdClass()，
     * 保证 json_encode 后是 {} 而不是 []（与装配层既有线报文一致）。
     * @param array<mixed, mixed> $schema
     */
    private static function exportSchema(array $schema, int $level): string
    {
        $indent = str_repeat('    ', $level);
        $inner = str_repeat('    ', $level + 1);
        $parts = [];
        foreach ($schema as $key => $item) {
            $keyCode = self::exportKey($key) . ' => ';
            if ($key === 'properties' && is_array($item) && $item === []) {
                $parts[] = $inner . $keyCode . 'new \stdClass(),';
                continue;
            }
            if ($key === 'properties' && is_array($item)) {
                $sub = [];
                $deeper = str_repeat('    ', $level + 2);
                foreach ($item as $name => $prop) {
                    $propCode = is_array($prop) ? self::exportSchema($prop, $level + 2) : self::exportValue($prop, $level + 2);
                    $sub[] = $deeper . self::exportKey((string) $name) . ' => ' . $propCode . ',';
                }
                $parts[] = $inner . $keyCode . "[\n" . implode("\n", $sub) . "\n{$inner}],";
                continue;
            }
            if (is_array($item)) {
                // enum/required 这类 list 走值序列，嵌套 map 继续递归
                $valueCode = array_is_list($item)
                    ? self::exportValue($item, $level + 1)
                    : self::exportSchema($item, $level + 1);
            } else {
                $valueCode = self::exportValue($item, $level + 1);
            }
            $parts[] = $inner . $keyCode . $valueCode . ',';
        }

        return "[\n" . implode("\n", $parts) . "\n{$indent}]";
    }

    private static function exportKey(string|int $key): string
    {
        if (is_int($key)) {
            return (string) $key;
        }

        return var_export($key, true);
    }

    private static function errorMessageKey(string $code): string
    {
        return strtolower($code);
    }

    /**
     * MFA/sudo 端点必须拿到数据库会话编号；公开找回端点不在本控制器内。
     *
     * @param array<string, mixed> $op
     */
    private static function requiresSessionAuthentication(array $op): bool
    {
        return ($op['sudo_required'] ?? false) === true
            || (is_string($op['handler'] ?? null)
                && str_starts_with((string) $op['handler'], 'Sandadmin\\Http\\SecurityController::'));
    }

    private static function classBasename(string $class): string
    {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * 权限码 → 常量名：去掉 system: 前缀（全仓主域），
     * 其余段大写蛇形拼接；mcp:dev:routes → MCP_DEV_ROUTES。
     */
    public static function permissionConst(string $code): string
    {
        $body = str_starts_with($code, 'system:') ? substr($code, 7) : $code;
        $name = strtoupper(str_replace([':', '-'], '_', $body));

        return $name;
    }

    /** 菜单键 → 常量名：system:user → SIDEBAR_USER（避让 system:menu:* 权限码前缀） */
    public static function menuConst(string $key): string
    {
        $body = str_starts_with($key, 'system:') ? substr($key, 7) : $key;
        $name = 'SIDEBAR_' . strtoupper(str_replace([':', '-'], '_', $body));

        return $name;
    }
}
