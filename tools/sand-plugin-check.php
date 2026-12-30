#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x N00 插件源码目录 / 发行 ZIP 静态合规校验器。

function spcUsage(): void
{
    echo "用法：php tools/sand-plugin-check.php [--json] <插件源码目录|发行ZIP>\n";
}

/** @param list<array{code:string,message:string,path:string|null}> $errors */
function spcError(array &$errors, string $code, string $message, ?string $path = null): void
{
    $errors[] = ['code' => $code, 'message' => $message, 'path' => $path];
}

function spcSlugValid(string $app): bool
{
    return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $app) === 1;
}

/** @return list<string> */
function spcReservedNames(): array
{
    return [
        'system', 'host', 'sandadmin', 'sand-admin', 'core', 'kernel', 'plugin', 'plugins',
        'default', 'pgsql', 'mysql', 'public', 'admin', 'api', 'setup', 'health', 'auth',
        'mcp', 'security', 'lifecycle',
    ];
}

function spcStem(string $app): string
{
    $raw = str_starts_with($app, 'sand-') ? substr($app, 5) : $app;

    return str_replace('-', '_', $raw);
}

function spcSemver(string $version): bool
{
    return preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version) === 1;
}

/** @return array{0:int,1:int,2:int} */
function spcVersionParts(string $version): array
{
    $parts = array_map('intval', explode('.', $version));

    return [$parts[0] ?? 0, $parts[1] ?? 0, $parts[2] ?? 0];
}

function spcCompareVersion(string $left, string $right): int
{
    return spcVersionParts($left) <=> spcVersionParts($right);
}

function spcMinVersionOk(string $candidate, string $minimum): bool
{
    $normalize = static function (string $version): string {
        $parts = explode('.', $version);
        while (count($parts) < 3) {
            $parts[] = '0';
        }

        return implode('.', array_slice($parts, 0, 3));
    };

    return spcCompareVersion($normalize($candidate), $normalize($minimum)) >= 0;
}

function spcDependencyRangeValid(string $range): bool
{
    $ends = explode(',', trim($range));
    if (count($ends) === 1) {
        return spcSemver(trim($ends[0]));
    }
    if (count($ends) !== 2) {
        return false;
    }
    $min = trim($ends[0]);
    $max = trim($ends[1]);

    return spcSemver($min) && spcSemver($max)
        && spcCompareVersion($min, $max) <= 0
        && spcVersionParts($min)[0] === spcVersionParts($max)[0];
}


/** @return list<array{path:string,full:string,symlink:bool}> */
function spcScanFiles(string $root): array
{
    $files = [];
    if (!is_dir($root)) {
        return $files;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $full = $item->getPathname();
        $relative = str_replace('\\', '/', substr($full, strlen($root) + 1));
        if (str_starts_with($relative, '.git/')) {
            continue;
        }
        $files[] = ['path' => $relative, 'full' => $full, 'symlink' => is_link($full)];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

    return $files;
}

function spcRemoveTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (!is_dir($path) || is_link($path)) {
        unlink($path);
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

/** @return array<string,mixed>|null */
function spcReadJsonFile(string $file): ?array
{
    $raw = is_file($file) ? file_get_contents($file) : false;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($decoded) ? $decoded : null;
}

function spcValidMigrationDirectory(string $directory): bool
{
    return preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#', $directory) === 1;
}

function spcLegacyName(): string
{
    return 'sandadmin' . '-artd';
}

/** @param list<array{code:string,message:string,path:string|null}> $errors */
function spcCheckManifest(string $pluginDir, array $manifest, array &$errors): void
{
    $app = $manifest['app'] ?? null;
    if (!is_string($app) || !spcSlugValid($app)) {
        spcError($errors, 'E_SLUG_INVALID', 'manifest.app 缺失或不是连字符小写标识', 'manifest.json');
        $app = '';
    }
    $stem = is_string($app) && $app !== '' ? spcStem($app) : '';
    $compact = is_string($app) ? str_replace('-', '', $app) : '';
    foreach (spcReservedNames() as $reserved) {
        if ($app === $reserved || $stem === str_replace('-', '_', $reserved) || $compact === str_replace('-', '', $reserved)) {
            spcError($errors, 'E_NAME_RESERVED', '插件标识命中宿主保留词：' . $reserved, 'manifest.json');
        }
    }
    foreach (['sand_system_', 'sand_host_', 'sand_core_', 'sand_kernel_'] as $prefix) {
        if ($stem !== '' && str_starts_with('sand_' . $stem . '_', $prefix)) {
            spcError($errors, 'E_NAME_RESERVED', '插件表前缀命中宿主保留前缀：' . $prefix, 'manifest.json');
        }
    }

    foreach (['version', 'license', 'kernel_api_min', 'table_prefix', 'namespace', 'source_dir'] as $field) {
        if (!array_key_exists($field, $manifest)) {
            spcError($errors, 'E_MANIFEST_FIELD', 'manifest 缺少必需字段：' . $field, 'manifest.json');
        }
    }
    if (!is_string($manifest['version'] ?? null) || !spcSemver((string) $manifest['version'])) {
        spcError($errors, 'E_MANIFEST_FIELD', 'manifest.version 必须是语义化版本', 'manifest.json');
    }
    if (($manifest['license'] ?? null) !== 'MIT') {
        spcError($errors, 'E_MANIFEST_FIELD', 'manifest.license 必须是 MIT', 'manifest.json');
    }
    $min = $manifest['kernel_api_min'] ?? null;
    if (!is_string($min) || !spcSemver($min) || spcVersionParts($min)[0] !== 1) {
        spcError($errors, 'E_KERNEL_API', 'kernel_api_min 必须是 1.x 语义化版本', 'manifest.json');
    }
    $max = $manifest['kernel_api_max'] ?? null;
    if ($max !== null && (!is_string($max) || !spcSemver($max) || !is_string($min) || spcCompareVersion($min, $max) > 0 || spcVersionParts($min)[0] !== spcVersionParts($max)[0])) {
        spcError($errors, 'E_KERNEL_API', 'kernel_api_max 存在时必须是语义化版本，且 min ≤ max、同主版本', 'manifest.json');
    }

    $databases = $manifest['databases'] ?? null;
    if (!is_array($databases) || $databases === [] || array_values(array_unique($databases)) !== array_values($databases)) {
        spcError($errors, 'E_DATABASE_DECL', 'manifest.databases 缺失、为空或含重复项', 'manifest.json');
        $databases = [];
    } else {
        foreach ($databases as $database) {
            if (!in_array($database, ['pgsql', 'mysql'], true)) {
                spcError($errors, 'E_DATABASE_DECL', 'manifest.databases 只允许 pgsql/mysql', 'manifest.json');
            }
        }
    }
    $supported = $manifest['supported_databases'] ?? null;
    if ($supported !== null) {
        $sortA = is_array($databases) ? array_values($databases) : [];
        $sortB = is_array($supported) ? array_values($supported) : [];
        sort($sortA);
        sort($sortB);
        if (!is_array($supported) || $supported === [] || $sortA !== $sortB) {
            spcError($errors, 'E_DATABASE_DECL', 'supported_databases 必须与 databases 一致', 'manifest.json');
        }
    }

    $requirements = $manifest['database_requirements'] ?? null;
    if (!is_array($requirements)) {
        spcError($errors, 'E_DATABASE_REQUIREMENT', 'database_requirements 缺失或不是对象', 'manifest.json');
    } elseif (is_array($databases)) {
        foreach ($databases as $database) {
            if (!is_string($database) || !in_array($database, ['pgsql', 'mysql'], true)) {
                continue;
            }
            $driverNeed = $requirements[$database] ?? null;
            if (!is_array($driverNeed)) {
                spcError($errors, 'E_DATABASE_REQUIREMENT', '数据库 ' . $database . ' 缺少 database_requirements 声明', 'manifest.json');
                continue;
            }
            $minVersion = $driverNeed['min_version'] ?? null;
            $floor = $database === 'pgsql' ? '15' : '8.4';
            if (!is_string($minVersion) || preg_match('/^\d+(?:\.\d+){0,2}$/', $minVersion) !== 1 || !spcMinVersionOk($minVersion, $floor)) {
                spcError($errors, 'E_DATABASE_REQUIREMENT', '数据库 ' . $database . ' 最低版本必须不低于 ' . $floor, 'manifest.json');
            }
            $extensions = $driverNeed['extensions'] ?? null;
            if (!is_array($extensions) || !array_key_exists('required', $extensions) || !array_key_exists('optional', $extensions) || !is_array($extensions['required']) || !is_array($extensions['optional'])) {
                spcError($errors, 'E_DATABASE_REQUIREMENT', '数据库 ' . $database . ' extensions 必须含 required/optional 列表', 'manifest.json');
            }
        }
    }

    $requires = $manifest['requires'] ?? null;
    if ($requires !== null) {
        if (!is_array($requires) || $requires === [] || array_is_list($requires)) {
            spcError($errors, 'E_DEPENDENCY_SYNTAX', 'manifest.requires 必须是非空对象；无依赖时省略该字段', 'manifest.json');
        } else {
            foreach ($requires as $dependency => $range) {
                if (!is_string($dependency) || !spcSlugValid($dependency)) {
                    spcError($errors, 'E_DEPENDENCY_SYNTAX', '依赖插件标识非法', 'manifest.json');
                    continue;
                }
                if ($dependency === $app) {
                    spcError($errors, 'E_DEPENDENCY_SYNTAX', '插件不能依赖自身', 'manifest.json');
                }
                if (!is_string($range) || !spcDependencyRangeValid($range)) {
                    spcError($errors, 'E_DEPENDENCY_SYNTAX', '依赖 ' . $dependency . ' 的 semver 区间非法', 'manifest.json');
                }
            }
        }
    }

    $expectedTablePrefix = $stem !== '' ? 'sand_' . $stem . '_' : '';
    if (($manifest['table_prefix'] ?? null) !== $expectedTablePrefix || preg_match('/^sand_[a-z0-9]+(?:_[a-z0-9]+)*_$/', (string) ($manifest['table_prefix'] ?? '')) !== 1) {
        spcError($errors, 'E_NAMESPACE_MISMATCH', 'table_prefix 必须是宿主统一计算的 ' . $expectedTablePrefix, 'manifest.json');
    }
    $expectedNamespace = 'plugin\\' . str_replace('-', '', (string) $app) . '\\src';
    $declaredNamespace = trim((string) ($manifest['namespace'] ?? ''), '\\');
    if ($declaredNamespace !== $expectedNamespace) {
        spcError($errors, 'E_NAMESPACE_MISMATCH', 'namespace 必须是 ' . $expectedNamespace, 'manifest.json');
    }
    if (($manifest['source_dir'] ?? null) !== 'src') {
        spcError($errors, 'E_NAMESPACE_MISMATCH', 'source_dir 必须固定为 src', 'manifest.json');
    }

    $permissions = $manifest['permissions'] ?? null;
    $permissionSet = [];
    if (!is_array($permissions) || $permissions === [] || !array_is_list($permissions)) {
        spcError($errors, 'E_PERMISSION_DOMAIN', 'manifest.permissions 必须是非空权限码列表', 'manifest.json');
    } else {
        foreach ($permissions as $permission) {
            if (!is_string($permission) || preg_match('/^[a-z][a-z0-9_]*(:[a-z0-9][a-z0-9_-]*){2}$/', $permission) !== 1) {
                spcError($errors, 'E_PERMISSION_DOMAIN', '权限码形状非法：' . var_export($permission, true), 'manifest.json');
                continue;
            }
            $domain = strstr($permission, ':', true);
            if (is_string($domain) && (in_array(str_replace('_', '-', $domain), spcReservedNames(), true) || preg_match('/^sand_(system|host|core|kernel)(_|$)/', $domain) === 1)) {
                spcError($errors, 'E_NAME_RESERVED', '权限码占用宿主保留域：' . $permission, 'manifest.json');
            }
            if ($stem !== '' && !str_starts_with($permission, 'sand_' . $stem . ':')) {
                spcError($errors, 'E_PERMISSION_DOMAIN', '权限码必须使用本插件域 sand_' . $stem . ':*：' . $permission, 'manifest.json');
            }
            if (isset($permissionSet[$permission])) {
                spcError($errors, 'E_PERMISSION_DOMAIN', '权限码重复：' . $permission, 'manifest.json');
            }
            $permissionSet[$permission] = true;
        }
    }

    $routes = $manifest['routes'] ?? null;
    $routeCount = 0;
    if (!is_array($routes) || $routes === [] || !array_is_list($routes)) {
        spcError($errors, 'E_ROUTE_DECL', 'manifest.routes 必须是非空路由声明列表', 'manifest.json');
    } else {
        $seenRoutes = [];
        foreach ($routes as $index => $route) {
            if (!is_array($route)) {
                spcError($errors, 'E_ROUTE_DECL', 'routes.' . $index . ' 必须是对象', 'manifest.json');
                continue;
            }
            $method = strtoupper((string) ($route['method'] ?? ''));
            $path = $route['path'] ?? null;
            $permission = $route['permission'] ?? null;
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                spcError($errors, 'E_ROUTE_DECL', 'routes.' . $index . '.method 非法', 'manifest.json');
            }
            $expectedPrefix = '/api/admin/v1/plugin/' . $app . '/';
            if (!is_string($path) || !str_starts_with($path, $expectedPrefix)) {
                spcError($errors, 'E_ROUTE_DECL', '后端路由必须位于 ' . $expectedPrefix . ' 下', 'manifest.json');
            } else {
                $routeCount++;
                $routeKey = $method . ' ' . $path;
                if (isset($seenRoutes[$routeKey])) {
                    spcError($errors, 'E_ROUTE_DECL', '路由重复：' . $routeKey, 'manifest.json');
                }
                $seenRoutes[$routeKey] = true;
            }
            if (!is_string($permission) || !isset($permissionSet[$permission])) {
                spcError($errors, 'E_ROUTE_DECL', '路由必须引用 manifest.permissions 中已声明权限', 'manifest.json');
            }
        }
    }

    $frontend = $manifest['frontend'] ?? null;
    if ($frontend !== null) {
        if (!is_array($frontend) || ($frontend['entry'] ?? null) !== 'plugin-web/' . $app || ($frontend['route_prefix'] ?? null) !== '/plugin/' . $app) {
            spcError($errors, 'E_MENU_DECL', 'frontend.entry 必须是 plugin-web/<app>，route_prefix 必须是 /plugin/<app>', 'manifest.json');
        }
        $menus = $manifest['menus'] ?? null;
        if (!is_array($menus) || $menus === [] || !array_is_list($menus)) {
            spcError($errors, 'E_MENU_DECL', '声明 frontend 时 menus 必须是非空列表', 'manifest.json');
        } else {
            foreach ($menus as $index => $menu) {
                if (!is_array($menu)) {
                    spcError($errors, 'E_MENU_DECL', 'menus.' . $index . ' 必须是对象', 'manifest.json');
                    continue;
                }
                $menuPath = $menu['path'] ?? null;
                if (!is_string($menuPath) || ($menuPath !== '/plugin/' . $app && !str_starts_with($menuPath, '/plugin/' . $app . '/'))) {
                    spcError($errors, 'E_MENU_DECL', '菜单 path 必须位于 /plugin/' . $app . ' 下', 'manifest.json');
                }
                $menuPermission = $menu['permission'] ?? null;
                if ($menuPermission !== null && (!is_string($menuPermission) || !isset($permissionSet[$menuPermission]))) {
                    spcError($errors, 'E_MENU_DECL', '菜单 permission 必须来自 manifest.permissions', 'manifest.json');
                }
            }
        }
    }

    $migrations = $manifest['migrations'] ?? null;
    $hasMigrationFiles = is_dir($pluginDir . '/database/migrations');
    if (!is_array($migrations)) {
        // null/缺键/空数组才算未声明；false、字符串等非法值必须拦住，
        // 否则打包放行后安装侧清单解析照样拒绝，包出得去装不上。
        if (array_key_exists('migrations', $manifest) && $migrations !== null && $migrations !== []) {
            spcError($errors, 'E_MIGRATION', 'migrations 必须是对象声明（不写即为无迁移），非法值：' . get_debug_type($migrations), 'manifest.json');
        } elseif ($hasMigrationFiles) {
            spcError($errors, 'E_MIGRATION', '存在 database/migrations 时发行清单必须声明受控 migrations', 'manifest.json');
        }
    } else {
        if (!$hasMigrationFiles) {
            spcError($errors, 'E_MIGRATION', '声明 migrations 但缺少 database/migrations 目录', 'manifest.json');
        }
        if (($migrations['namespace'] ?? null) !== $app) {
            spcError($errors, 'E_MIGRATION', 'migrations.namespace 必须与插件 app 一致', 'manifest.json');
        }
        $directories = $migrations['directories'] ?? null;
        if (!is_array($directories) || array_is_list($directories)) {
            spcError($errors, 'E_MIGRATION', 'migrations.directories 必须是驱动到目录的对象', 'manifest.json');
        } else {
            $expectedDirectories = [];
            foreach (is_array($manifest['databases'] ?? null) ? $manifest['databases'] : [] as $database) {
                if (is_string($database) && in_array($database, ['pgsql', 'mysql'], true)) {
                    $expectedDirectories[$database] = 'database/migrations/' . $database;
                }
            }
            $actualDirectories = $directories;
            ksort($actualDirectories);
            ksort($expectedDirectories);
            if ($actualDirectories !== $expectedDirectories) {
                spcError($errors, 'E_MIGRATION', 'migrations.directories 必须按数据库声明 database/migrations/<driver>', 'manifest.json');
            }
        }
    }


    $uninstall = $manifest['uninstall'] ?? null;
    if (!is_array($uninstall) || ($uninstall['data_policy'] ?? null) !== 'retain' || ($uninstall['purge_data_default'] ?? true) !== false) {
        spcError($errors, 'E_UNINSTALL_POLICY', 'uninstall 必须声明 data_policy=retain 且 purge_data_default=false', 'manifest.json');
    }

    $ai = $manifest['ai'] ?? null;
    if ($ai !== null) {
        if (!is_array($ai) || ($ai['optional'] ?? false) !== true || !is_string($ai['extension'] ?? null)) {
            spcError($errors, 'E_AI_HARD_DEPENDENCY', 'ai 声明必须 optional=true 且给出 extension 文件', 'manifest.json');
        } else {
            if (is_array($requires) && array_key_exists('sand-ai', $requires)) {
                spcError($errors, 'E_AI_HARD_DEPENDENCY', '可选 AI 适配不得把 sand-ai 写成硬依赖', 'manifest.json');
            }
            $aiFile = $pluginDir . '/' . $ai['extension'];
            if (!is_file($aiFile)) {
                spcError($errors, 'E_AI_HARD_DEPENDENCY', 'ai.extension 文件不存在', (string) $ai['extension']);
            } else {
                $content = file_get_contents($aiFile);
                if (is_string($content) && preg_match('/^\s*(use|require|include)[^\n]*(sandai|sand-ai|AiToolRegistry|AiAgentRegistry|AiKnowledgeService)/mi', $content) === 1) {
                    spcError($errors, 'E_AI_HARD_DEPENDENCY', '可选 AI 适配文件存在对 sand-ai 运行期的硬引用', (string) $ai['extension']);
                }
            }
        }
    }
}

/** @param list<array{code:string,message:string,path:string|null}> $errors */
function spcCheckStructure(string $pluginDir, array $manifest, array &$errors, bool $releasePayload = false): void
{
    $required = ['README.md', 'LICENSE', 'composer.lock', 'sbom.cdx.json', 'config/app.php', 'config/route.php', 'config/route.generated.php', 'contract/openapi.yaml', 'src'];
    if (!$releasePayload) {
        $required[] = 'tests';
    }
    foreach ($required as $relative) {
        if (!file_exists($pluginDir . '/' . $relative)) {
            spcError($errors, 'E_STRUCTURE_MISSING', '缺少必需路径：' . $relative, $relative);
        }
    }

    $composer = spcReadJsonFile($pluginDir . '/composer.lock');
    if (!is_array($composer) || !array_key_exists('packages', $composer) || !array_key_exists('content-hash', $composer)) {
        spcError($errors, 'E_STRUCTURE_MISSING', 'composer.lock 缺失或不是有效 Composer lock 结构', 'composer.lock');
    }
    $sbom = spcReadJsonFile($pluginDir . '/sbom.cdx.json');
    if (!is_array($sbom) || ($sbom['bomFormat'] ?? null) !== 'CycloneDX' || version_compare((string) ($sbom['specVersion'] ?? '0'), '1.5', '<') || !array_key_exists('metadata', $sbom)) {
        spcError($errors, 'E_STRUCTURE_MISSING', 'sbom.cdx.json 缺失或不是 CycloneDX 1.5+ 元数据', 'sbom.cdx.json');
    }
    $license = is_file($pluginDir . '/LICENSE') ? file_get_contents($pluginDir . '/LICENSE') : false;
    if (!is_string($license) || !str_contains($license, 'MIT License') || !str_contains($license, 'Permission is hereby granted')) {
        spcError($errors, 'E_STRUCTURE_MISSING', 'LICENSE 缺失或不是完整 MIT 文本', 'LICENSE');
    }

    $app = is_string($manifest['app'] ?? null) ? $manifest['app'] : '';
    $frontend = $manifest['frontend'] ?? null;
    if (is_array($frontend)) {
        $frontendDir = $pluginDir . '/plugin-web/' . $app;
        if (!is_dir($frontendDir)) {
            spcError($errors, 'E_STRUCTURE_MISSING', '前端声明存在但缺少目录：' . 'plugin-web/' . $app, 'plugin-web/' . $app);
        } elseif (!is_file($frontendDir . '/index.ts') && !is_file($frontendDir . '/index.tsx')) {
            spcError($errors, 'E_STRUCTURE_MISSING', '前端声明存在但缺少宿主注册入口 index.ts(x)', 'plugin-web/' . $app . '/index.tsx');
        }
    }

    $openapi = is_file($pluginDir . '/contract/openapi.yaml') ? file_get_contents($pluginDir . '/contract/openapi.yaml') : false;
    if (!is_string($openapi) || !str_contains($openapi, 'x-permission:')) {
        spcError($errors, 'E_PERMISSION_DOMAIN', 'OpenAPI 后端路由必须声明 x-permission', 'contract/openapi.yaml');
    }
    $generatedRoute = is_file($pluginDir . '/config/route.generated.php') ? file_get_contents($pluginDir . '/config/route.generated.php') : false;
    if (!is_string($generatedRoute) || !str_contains($generatedRoute, 'PluginHttpEntry::callback(') || preg_match('/Route::(?:get|post|put|patch|delete)\s*\([^\n]*\[[^\]]+::class/i', $generatedRoute) === 1) {
        spcError($errors, 'E_ROUTE_DECL', '生成路由必须经 PluginHttpEntry 接入宿主认证、权限与插件状态门禁', 'config/route.generated.php');
    }
    $controllerFiles = glob($pluginDir . '/src/Controller/*.php') ?: [];
    foreach ($controllerFiles as $controllerFile) {
        $controller = file_get_contents($controllerFile);
        if (is_string($controller) && str_contains($controller, 'function index') && !str_contains($controller, 'PluginConnectionIdentity')) {
            spcError($errors, 'E_ROUTE_DECL', '插件控制器必须接收宿主签发连接身份，不得作为匿名控制器直挂', substr($controllerFile, strlen($pluginDir) + 1));
        }
    }
    $routes = is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
    foreach ($routes as $route) {
        if (!is_array($route) || !is_string($route['path'] ?? null)) {
            continue;
        }
        if (!is_string($openapi) || !str_contains($openapi, $route['path'])) {
            spcError($errors, 'E_ROUTE_DECL', 'OpenAPI 片段缺少清单声明路由：' . $route['path'], 'contract/openapi.yaml');
        }
    }

    $tablePrefix = (string) ($manifest['table_prefix'] ?? '');
    // 迁移目录内容检查只在清单声明受控 migrations 时进行：databases 只是兼容宣告，
    // 没有数据库变更的插件（纯前端/纯接口）不该被逼着带空迁移目录。
    $directories = [];
    if (is_array($manifest['migrations'] ?? null)) {
        foreach (is_array($manifest['databases'] ?? null) ? $manifest['databases'] : [] as $database) {
            if (is_string($database) && in_array($database, ['pgsql', 'mysql'], true)) {
                $directories[$database] = 'database/migrations/' . $database;
            }
        }
    }
    foreach ($directories as $database => $relativeDir) {
        $migrationDir = $pluginDir . '/' . $relativeDir;
        if (!is_dir($migrationDir)) {
            spcError($errors, 'E_MIGRATION', '声明 migrations 的方言目录缺失：' . $relativeDir, $relativeDir);
            continue;
        }
        if (!is_array(spcReadJsonFile($migrationDir . '/schema-contract.json'))) {
            spcError($errors, 'E_MIGRATION', '迁移目录缺少合法 schema-contract.json：' . $relativeDir, $relativeDir . '/schema-contract.json');
        }
        $sqlFiles = glob($migrationDir . '/*.sql') ?: [];
        $upFiles = [];
        foreach ($sqlFiles as $file) {
            if (!str_ends_with($file, '.down.sql')) {
                $upFiles[] = $file;
            }
        }
        if ($upFiles === []) {
            spcError($errors, 'E_MIGRATION', $relativeDir . ' 里没有迁移文件', $relativeDir);
        }
        foreach ($upFiles as $file) {
            $label = $relativeDir . '/' . basename($file);
            if (preg_match('/^\d{4}_[a-z0-9_]+\.sql$/', basename($file)) !== 1) {
                spcError($errors, 'E_MIGRATION', '迁移文件名必须是 0001_name.sql 形态：' . $label, $label);
            }
            $down = preg_replace('/\.sql$/', '.down.sql', $file);
            if (!is_string($down) || !is_file($down)) {
                spcError($errors, 'E_MIGRATION', '迁移缺少同名回退文件：' . $label, $label);
            }
            $sql = file_get_contents($file);
            if (!is_string($sql)) {
                continue;
            }
            if (preg_match('/sand_system_|GRANT\b|CREATE\s+FUNCTION|COPY\s+.*\bPROGRAM\b|LOAD\s+DATA/i', $sql) === 1) {
                spcError($errors, 'E_MIGRATION', '迁移含禁止语句或内核表：' . $label, $label);
            }
            if (preg_match_all('/\b(?:CREATE|ALTER|DROP)\s+TABLE(?:\s+IF\s+(?:NOT\s+)?EXISTS)?\s+[`"\[]?([a-zA-Z0-9_]+)/i', $sql, $matches) > 0) {
                foreach ($matches[1] as $table) {
                    if ($tablePrefix !== '' && !str_starts_with(strtolower($table), strtolower($tablePrefix))) {
                        spcError($errors, 'E_MIGRATION', '迁移越权操作非本插件前缀表 ' . $table . '：' . $label, $label);
                    }
                }
            }
        }
    }
}

/** @param list<array{code:string,message:string,path:string|null}> $errors */
function spcCheckFiles(string $pluginDir, array $manifest, array &$errors): void
{
    $expectedNamespace = trim((string) ($manifest['namespace'] ?? ''), '\\');
    foreach (spcScanFiles($pluginDir) as $file) {
        $relative = $file['path'];
        if ($file['symlink']) {
            spcError($errors, 'E_ZIP_UNSAFE', '源码目录禁止软链接：' . $relative, $relative);
            continue;
        }
        if (str_starts_with($relative, 'vendor/') || str_starts_with($relative, 'node_modules/') || str_starts_with($relative, 'output/')) {
            spcError($errors, 'E_FORBIDDEN_FILE', '存在禁止入包目录：' . $relative, $relative);
        }
        $base = basename($relative);
        if (in_array($base, ['.env', 'install.sql', 'update.sql', 'uninstall.sql', '.DS_Store'], true) || preg_match('/\.(log|tmp|bak|swp)$/i', $base) === 1) {
            spcError($errors, 'E_FORBIDDEN_FILE', '存在临时文件或旧安装器残留：' . $relative, $relative);
        }
        if (str_contains(strtolower($relative), spcLegacyName())) {
            spcError($errors, 'E_FORBIDDEN_FILE', '存在旧前端目录名残留：' . $relative, $relative);
        }
        $size = filesize($file['full']);
        if (!is_int($size) || $size > 1024 * 1024) {
            continue;
        }
        $content = file_get_contents($file['full']);
        if (!is_string($content)) {
            continue;
        }
        if (str_contains($content, '{{')) {
            spcError($errors, 'E_PLACEHOLDER', '模板占位符未替换：' . $relative, $relative);
        }
        if (stripos($content, spcLegacyName()) !== false) {
            spcError($errors, 'E_FORBIDDEN_FILE', '内容含旧前端目录名残留：' . $relative, $relative);
        }
        if (preg_match('#(/Users/|/home/|[A-Za-z]:\\\\|\.\./\.\./server/|\.\./sandadmin/)#', $content) === 1) {
            spcError($errors, 'E_FORBIDDEN_FILE', '内容含跨仓硬路径依赖：' . $relative, $relative);
        }
        if (in_array($base, ['README.md', 'uninstall.php'], true) && preg_match('/purge_data\s*=\s*true|默认删除|删表清理/i', $content) === 1) {
            spcError($errors, 'E_UNINSTALL_POLICY', '卸载文档或钩子不得默认删表：' . $relative, $relative);
        }
        if (str_ends_with($relative, '.php')) {
            $command = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file['full']) . ' 2>&1';
            $lines = [];
            $status = 0;
            exec($command, $lines, $status);
            if ($status !== 0) {
                spcError($errors, 'E_PHP_SYNTAX', 'PHP 语法错误：' . implode(' ', $lines), $relative);
            }
            if (str_starts_with($relative, 'src/') && $expectedNamespace !== '' && preg_match('/^namespace\s+([^;]+);/m', $content, $match) === 1) {
                $namespaceName = trim($match[1]);
                if ($namespaceName !== $expectedNamespace && !str_starts_with($namespaceName, $expectedNamespace . '\\')) {
                    spcError($errors, 'E_NAMESPACE_MISMATCH', 'PHP 命名空间与 manifest.namespace 不一致：' . $namespaceName, $relative);
                }
            }
        }
    }
}

/** @param list<array{code:string,message:string,path:string|null}> $errors @return array{root:string,cleanup:string|null}|null */
function spcPrepareZip(string $zipPath, array &$errors): ?array
{
    if (!class_exists(ZipArchive::class)) {
        spcError($errors, 'E_INPUT', '当前 PHP 缺少 zip 扩展');
        return null;
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        spcError($errors, 'E_INPUT', 'ZIP 无法打开');
        return null;
    }
    $names = [];
    $archiveFiles = [];
    $expandedBytes = 0;
    $maxEntries = 2048;
    $maxExpandedBytes = 128 * 1024 * 1024;
    if ($zip->numFiles > $maxEntries) {
        spcError($errors, 'E_ZIP_UNSAFE', 'ZIP 条目数超过安全上限 2048');
        $zip->close();
        return null;
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if (!is_array($stat) || !is_string($stat['name'] ?? null)) {
            continue;
        }
        $name = str_replace('\\', '/', $stat['name']);
        $names[] = $name;
        if (!str_ends_with($name, '/')) {
            $archiveFiles[$name] = true;
        }
        $size = $stat['size'] ?? 0;
        if (is_int($size) && $size > 0) {
            $expandedBytes += $size;
        }
        if ($expandedBytes > $maxExpandedBytes) {
            spcError($errors, 'E_ZIP_UNSAFE', 'ZIP 展开体积超过安全上限 128MiB');
            $zip->close();
            return null;
        }
        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:\//', $name) === 1 || str_contains($name, "\0") || str_contains($name, '../') || str_ends_with($name, '/..') || $name === '..') {
            spcError($errors, 'E_ZIP_UNSAFE', 'ZIP 含路径穿越或绝对路径：' . $name);
        }
        $mode = 0;
        $opsys = 0;
        $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && is_int($attr)) {
            $mode = ($attr >> 16) & 0xF000;
        }
        if ($mode === 0xA000) {
            spcError($errors, 'E_ZIP_UNSAFE', 'ZIP 含软链接条目：' . $name);
        }
    }
    foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md', 'checksums.json'] as $rootFile) {
        if (!in_array($rootFile, $names, true)) {
            spcError($errors, 'E_ZIP_LAYOUT', '发行 ZIP 缺少根文件：' . $rootFile);
        }
    }
    if ($errors !== []) {
        $zip->close();
        return null;
    }
    $manifestRaw = $zip->getFromName('manifest.json');
    $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
    $app = is_array($manifest) && is_string($manifest['app'] ?? null) ? $manifest['app'] : '';
    if ($app === '' || !spcSlugValid($app)) {
        spcError($errors, 'E_ZIP_LAYOUT', 'ZIP 根 manifest.json 缺少合法 app');
        $zip->close();
        return null;
    }
    $payloadPrefix = 'plugin/' . $app . '/';
    $payloadNames = array_filter($names, static fn(string $name): bool => str_starts_with($name, $payloadPrefix) && !str_ends_with($name, '/'));
    if ($payloadNames === []) {
        spcError($errors, 'E_ZIP_LAYOUT', '发行 ZIP 缺少业务载荷目录：' . $payloadPrefix);
    }
    foreach (['src/', 'contract/'] as $requiredDir) {
        $found = false;
        foreach ($names as $name) {
            if (str_starts_with($name, $payloadPrefix . $requiredDir)) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            spcError($errors, 'E_ZIP_LAYOUT', '发行 ZIP 缺少必需载荷目录：' . $payloadPrefix . $requiredDir);
        }
    }
    foreach ($names as $name) {
        if (str_contains($name, '/vendor/') || str_starts_with($name, 'vendor/') || str_contains($name, '/node_modules/') || str_starts_with($name, 'node_modules/')) {
            spcError($errors, 'E_FORBIDDEN_FILE', '发行 ZIP 含禁止依赖目录：' . $name);
        }
    }
    if ($errors !== []) {
        $zip->close();
        return null;
    }

    $extractDir = sys_get_temp_dir() . '/sand-plugin-check-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($extractDir, 0700, true) && !is_dir($extractDir)) {
        spcError($errors, 'E_INPUT', '无法创建 ZIP 解包临时目录');
        $zip->close();
        return null;
    }
    chmod($extractDir, 0700);
    if (!$zip->extractTo($extractDir)) {
        spcRemoveTree($extractDir);
        spcError($errors, 'E_INPUT', 'ZIP 解包失败');
        $zip->close();
        return null;
    }
    $rootManifest = spcReadJsonFile($extractDir . '/manifest.json');
    if (!is_array($rootManifest)) {
        spcError($errors, 'E_ZIP_LAYOUT', 'ZIP 根 manifest.json 缺失或不是合法 JSON 对象');
    }
    $payloadRoot = $extractDir . '/' . rtrim($payloadPrefix, '/');
    foreach (['manifest.json', 'composer.lock', 'sbom.cdx.json', 'LICENSE', 'README.md'] as $rootFile) {
        $rootPath = $extractDir . '/' . $rootFile;
        $payloadPath = $payloadRoot . '/' . $rootFile;
        if (is_file($rootPath) && !file_exists($payloadPath) && copy($rootPath, $payloadPath) === false) {
            spcError($errors, 'E_INPUT', '无法同步发行根文件用于载荷体检：' . $rootFile);
        }
    }

    $checksumRaw = $zip->getFromName('checksums.json');
    $checksums = is_string($checksumRaw) ? json_decode($checksumRaw, true) : null;
    $zip->close();
    if (!is_array($checksums) || ($checksums['algorithm'] ?? null) !== 'sha256' || !is_array($checksums['files'] ?? null)) {
        spcError($errors, 'E_CHECKSUM', 'checksums.json 缺失或不是 sha256 校验清单');
    } else {
        $covered = [];
        foreach ($checksums['files'] as $name => $expected) {
            if (!is_string($name) || !is_string($expected) || preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
                spcError($errors, 'E_CHECKSUM', 'checksums.json 条目非法');
                continue;
            }
            $name = str_replace('\\', '/', $name);
            if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:\//', $name) === 1 || str_contains($name, "\0") || str_contains($name, '../') || str_ends_with($name, '/..') || $name === '..' || str_ends_with($name, '/')) {
                spcError($errors, 'E_CHECKSUM', '校验清单含非法路径：' . $name);
                continue;
            }
            if (!isset($archiveFiles[$name])) {
                spcError($errors, 'E_CHECKSUM', '校验清单指向非 ZIP 成员：' . $name);
                continue;
            }
            $covered[$name] = true;
            $full = $extractDir . '/' . $name;
            if (!is_file($full)) {
                spcError($errors, 'E_CHECKSUM', '校验清单指向不存在文件：' . $name);
                continue;
            }
            $digest = hash_file('sha256', $full);
            if ($digest !== $expected) {
                spcError($errors, 'E_CHECKSUM', 'ZIP 文件摘要不一致：' . $name);
            }
        }
        foreach ($names as $name) {
            if ($name === 'checksums.json' || str_ends_with($name, '/')) {
                continue;
            }
            if (!isset($covered[$name])) {
                spcError($errors, 'E_CHECKSUM', 'ZIP 含未纳入校验清单的文件：' . $name);
            }
        }
    }

    return ['root' => $extractDir . '/' . rtrim($payloadPrefix, '/'), 'cleanup' => $extractDir];
}

$args = $_SERVER['argv'];
array_shift($args);
$json = false;
$target = null;
foreach ($args as $arg) {
    if ($arg === '--json') {
        $json = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        spcUsage();
        exit(0);
    } elseif ($target === null && !str_starts_with($arg, '-')) {
        $target = $arg;
    } else {
        spcUsage();
        exit(2);
    }
}
if ($target === null) {
    spcUsage();
    exit(2);
}

$input = rtrim($target, '/');
$errors = [];
$cleanup = null;
$targetType = 'source';
if (is_dir($input)) {
    $pluginRoot = $input;
} elseif (is_file($input) && str_ends_with(strtolower($input), '.zip')) {
    $targetType = 'zip';
    $prepared = spcPrepareZip($input, $errors);
    if ($prepared === null) {
        $pluginRoot = null;
    } else {
        $pluginRoot = $prepared['root'];
        $cleanup = $prepared['cleanup'];
    }
} else {
    $pluginRoot = null;
    spcError($errors, 'E_INPUT', '输入不是存在的插件源码目录或 .zip 文件');
}

$manifest = [];
$summary = ['files' => 0, 'php_files' => 0, 'checks' => 0];
if ($pluginRoot !== null && is_dir($pluginRoot)) {
    $manifest = spcReadJsonFile($pluginRoot . '/manifest.json') ?? [];
    if ($manifest === []) {
        spcError($errors, 'E_MANIFEST_JSON', 'manifest.json 缺失或不是合法 JSON 对象', 'manifest.json');
    } else {
        spcCheckManifest($pluginRoot, $manifest, $errors);
        spcCheckStructure($pluginRoot, $manifest, $errors, $targetType === 'zip');
        spcCheckFiles($pluginRoot, $manifest, $errors);
    }
    $files = spcScanFiles($pluginRoot);
    $summary['files'] = count($files);
    $summary['php_files'] = count(array_filter($files, static fn(array $file): bool => str_ends_with($file['path'], '.php')));
}
$summary['checks'] = 18;
$ok = $errors === [];
$result = [
    'ok' => $ok,
    'target_type' => $targetType,
    'target' => $input,
    'summary' => $summary,
    'errors' => $errors,
];
if ($json) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} elseif ($ok) {
    echo "PASS 插件合规体检通过（{$summary['files']} 个文件，{$summary['php_files']} 个 PHP 文件）\n";
} else {
    foreach ($errors as $error) {
        $where = $error['path'] !== null ? ' [' . $error['path'] . ']' : '';
        fwrite(STDERR, 'FAIL [' . $error['code'] . ']' . $where . ' ' . $error['message'] . "\n");
    }
    fwrite(STDERR, 'FAIL 插件合规体检未通过（' . count($errors) . " 项）\n");
}
if (is_string($cleanup)) {
    spcRemoveTree($cleanup);
}
exit($ok ? 0 : 1);
