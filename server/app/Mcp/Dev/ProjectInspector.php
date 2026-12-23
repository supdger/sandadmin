<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/** 只读项目现状探针：目录、构建形态、数据库配置摘要、模块与路由。 */
final class ProjectInspector
{
    public function __construct(private readonly string $repoRoot)
    {
    }

    /** @return array<string, mixed> */
    public function inspect(): array
    {
        return [
            'repo_root' => $this->repoRoot,
            'directory_standard' => [
                'backend' => 'server/',
                'kernel' => 'server/plugin/sandadmin/src/',
                'host_shell' => 'server/app/',
                'frontend' => 'admin-web/',
                'contract' => 'contract/openapi.yaml + contract/api-conventions.md',
                'host_migrations' => 'server/plugin/sandadmin/database/migrations/',
            ],
            'build' => $this->buildSummary(),
            'database' => $this->databaseSummary(),
            'modules' => $this->moduleSummary(),
            'routes' => $this->routeSummary(),
        ];
    }

    /** @return array<string, mixed> */
    private function buildSummary(): array
    {
        $serverRoot = $this->repoRoot . '/server';
        $manifestFile = $serverRoot . '/build-manifest.json';
        $manifest = is_file($manifestFile) ? file_get_contents($manifestFile) : false;
        $decoded = is_string($manifest) ? json_decode($manifest, true) : null;

        return [
            'build_kind' => is_array($decoded) && is_string($decoded['build_kind'] ?? null) ? $decoded['build_kind'] : 'unknown',
            'dev_build_marker' => is_file($serverRoot . '/.sand-dev-build'),
        ];
    }

    /** @return array<string, mixed> 只返回形状，不返回主机、账号、密码或完整 URL */
    private function databaseSummary(): array
    {
        $type = getenv('DB_TYPE');
        $type = is_string($type) && trim($type) !== '' ? strtolower(trim($type)) : 'pgsql(default)';
        $readHost = getenv('DB_READ_HOST');
        $migrationUrl = getenv('DB_MIGRATION_URL');
        $migrationUser = getenv('DB_MIGRATION_USER');

        return [
            'configured_type' => $type,
            'primary_connection' => 'env DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASSWORD（值不输出）',
            'read_replica_registered' => is_string($readHost) && trim($readHost) !== '',
            'migration_connection_registered' => (is_string($migrationUrl) && trim($migrationUrl) !== '')
                || (is_string($migrationUser) && trim($migrationUser) !== ''),
            'supported_databases' => ['PostgreSQL 15+', 'MySQL 8.4 LTS+'],
            'config_file' => 'server/config/database.php',
        ];
    }

    /** @return array<string, list<string>> */
    private function moduleSummary(): array
    {
        $result = [
            'kernel_modules' => [],
            'application_services' => [],
            'plugins' => [],
        ];
        $moduleRoot = $this->repoRoot . '/server/plugin/sandadmin/src/Module';
        if (is_dir($moduleRoot)) {
            foreach (scandir($moduleRoot) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($moduleRoot . '/' . $entry)) {
                    $result['kernel_modules'][] = $entry;
                }
            }
            sort($result['kernel_modules']);
        }
        $applicationRoot = $this->repoRoot . '/server/plugin/sandadmin/src/Application';
        if (is_dir($applicationRoot)) {
            foreach (scandir($applicationRoot) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($applicationRoot . '/' . $entry)) {
                    $result['application_services'][] = $entry;
                }
            }
            sort($result['application_services']);
        }
        $pluginRoot = $this->repoRoot . '/server/plugin';
        if (is_dir($pluginRoot)) {
            foreach (scandir($pluginRoot) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($pluginRoot . '/' . $entry)) {
                    $result['plugins'][] = $entry;
                }
            }
            sort($result['plugins']);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function routeSummary(): array
    {
        $routes = [];
        $routeFile = $this->repoRoot . '/server/plugin/sandadmin/config/route.generated.php';
        $content = is_file($routeFile) ? file_get_contents($routeFile) : false;
        if (is_string($content)) {
            $count = preg_match_all(
                "/Route::(get|post|put|patch|delete)\\('([^']+)'\\s*,\\s*\\[([A-Za-z0-9_\\\\]+)::class\\s*,\\s*'([^']+)'\\]\\)/",
                $content,
                $matches,
                PREG_SET_ORDER,
            );
            if (is_int($count) && $count > 0) {
                foreach ($matches as $match) {
                    $routes[] = [
                        'method' => strtoupper($match[1]),
                        'path' => $match[2],
                        'handler' => $match[3] . '::' . $match[4],
                    ];
                }
            }
        }
        $methods = [];
        foreach ($routes as $route) {
            $method = (string) $route['method'];
            $methods[$method] = ($methods[$method] ?? 0) + 1;
        }
        ksort($methods);

        return [
            'source' => 'server/plugin/sandadmin/config/route.generated.php',
            'count' => count($routes),
            'methods' => $methods,
            'items' => array_slice($routes, 0, 300),
            'truncated' => count($routes) > 300,
        ];
    }
}
