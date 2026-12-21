<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Probe;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sandadmin\CrudMcp\Contract\ProjectProbeInterface;
use Sandadmin\CrudMcp\Contract\ProjectProfile;
use Sandadmin\CrudMcp\Security\PathGuard;
use Sandadmin\CrudMcp\Security\PathPolicy;
use Sandadmin\CrudMcp\Workspace\WorkspaceBaseline;
use SplFileInfo;

/**
 * 只读项目结构、契约、迁移与既有 CRUD 形状探针。
 */
final readonly class ProjectProbe implements ProjectProbeInterface
{
    public function inspect(string $repoRoot): ProjectProfile
    {
        $probePolicy = new PathPolicy($repoRoot);
        $root = $probePolicy->repoRoot;

        $backendRoot = 'server/plugin/sandadmin';
        $frontendRoot = 'admin-web';
        $contractPath = 'contract/openapi.yaml';
        $migrationsDir = $backendRoot . '/database/migrations';
        $published = $this->scanMigrations($root, $migrationsDir);
        $plugins = $this->scanPlugins($root);
        $policy = new PathPolicy($repoRoot, $published);
        $guard = new PathGuard($policy);
        $baseline = new WorkspaceBaseline($guard);
        $snapshot = $baseline->capture();
        $capabilities = $this->capabilities($root, $snapshot->dirtyFiles, $plugins);

        return new ProjectProfile(
            repoRoot: $root,
            branch: $snapshot->branch,
            headCommit: $snapshot->headCommit,
            backendRoot: $backendRoot,
            frontendRoot: $frontendRoot,
            contractPath: $contractPath,
            migrationsDir: $migrationsDir,
            publishedMigrations: $published,
            pluginDirs: $plugins,
            capabilities: $capabilities,
        );
    }

    /**
     * @return list<string>
     */
    private function scanMigrations(string $root, string $migrationsDir): array
    {
        $base = $root . '/' . $migrationsDir;
        if (!is_dir($base)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (!$item->isFile() || !str_ends_with($item->getFilename(), '.sql')) {
                continue;
            }
            $full = str_replace('\\', '/', $item->getPathname());
            $prefix = $root . '/';
            if (str_starts_with($full, $prefix)) {
                $files[] = substr($full, strlen($prefix));
            }
        }
        sort($files, SORT_STRING);

        return array_values(array_unique($files));
    }

    /**
     * @return list<string>
     */
    private function scanPlugins(string $root): array
    {
        $base = $root . '/server/plugin';
        if (!is_dir($base)) {
            return [];
        }
        $dirs = [];
        foreach (scandir($base) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === 'sandadmin' || str_starts_with($name, '.')) {
                continue;
            }
            if (is_dir($base . '/' . $name)) {
                $dirs[] = 'server/plugin/' . $name;
            }
        }
        sort($dirs, SORT_STRING);

        return $dirs;
    }

    /**
     * @param list<string> $dirtyFiles
     * @param list<string> $plugins
     *
     * @return list<string>
     */
    private function capabilities(string $root, array $dirtyFiles, array $plugins): array
    {
        $required = [
            'contract/openapi.yaml',
            'server/plugin/sandadmin/database/id-strategy.json',
            'admin-web/src/routes/index.tsx',
            'admin-web/src/i18n/i18n.ts',
        ];
        $caps = [];
        $missing = [];
        foreach ($required as $path) {
            if (is_file($root . '/' . $path)) {
                $caps[] = 'present:' . $path;
            } else {
                $caps[] = 'drift:missing:' . $path;
                $missing[] = $path;
            }
        }
        if (!is_dir($root . '/server/plugin/sandadmin/database/migrations')) {
            $caps[] = 'drift:missing:server/plugin/sandadmin/database/migrations';
            $missing[] = 'server/plugin/sandadmin/database/migrations';
        } else {
            $caps[] = 'present:server/plugin/sandadmin/database/migrations';
        }

        $invalid = [];
        $idPath = $root . '/server/plugin/sandadmin/database/id-strategy.json';
        if (is_file($idPath)) {
            $decoded = json_decode((string) file_get_contents($idPath), true);
            if (is_array($decoded) && isset($decoded['tables']) && is_array($decoded['tables'])) {
                $caps[] = 'id_strategy:valid';
            } else {
                $caps[] = 'drift:invalid:server/plugin/sandadmin/database/id-strategy.json';
                $invalid[] = 'id-strategy';
            }
        }

        $contractFile = $root . '/contract/openapi.yaml';
        if (is_file($contractFile)) {
            $contract = (string) file_get_contents($contractFile);
            foreach (['x-permission-tree:', 'x-sidebar-menus:', 'x-admin-permissions:', 'paths:', 'components:'] as $anchor) {
                if (str_contains($contract, "
" . $anchor)) {
                    $caps[] = 'contract_anchor:' . rtrim($anchor, ':');
                } else {
                    $caps[] = 'drift:contract-anchor:' . rtrim($anchor, ':');
                    $invalid[] = 'contract-' . $anchor;
                }
            }
        }

        foreach ([
            'server/plugin/sandadmin/database/migrations/schema-contract.json' => 'schema_contract',
            'server/plugin/sandadmin/database/migrations/mysql/schema-contract.json' => 'mysql_schema_contract',
        ] as $path => $label) {
            $file = $root . '/' . $path;
            if (!is_file($file)) {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && isset($decoded['namespaces']) && is_array($decoded['namespaces'])) {
                $caps[] = $label . ':valid';
            } else {
                $caps[] = 'drift:invalid:' . $path;
                $invalid[] = $label;
            }
        }

        $routeFile = $root . '/admin-web/src/routes/index.tsx';
        if (is_file($routeFile)) {
            $routes = (string) file_get_contents($routeFile);
            if (str_contains($routes, 'import.meta.glob') && str_contains($routes, './modules/*.tsx')) {
                $caps[] = 'routes:module_glob';
            } else {
                $caps[] = 'drift:invalid:admin-web/src/routes/index.tsx';
                $invalid[] = 'routes';
            }
        }
        $i18nFile = $root . '/admin-web/src/i18n/i18n.ts';
        if (is_file($i18nFile)) {
            $i18n = (string) file_get_contents($i18nFile);
            if (str_contains($i18n, 'import.meta.glob') && str_contains($i18n, './locales/zh-CN/*.ts')) {
                $caps[] = 'i18n:locale_glob';
            } else {
                $caps[] = 'drift:invalid:admin-web/src/i18n/i18n.ts';
                $invalid[] = 'i18n';
            }
        }

        $postHits = [
            'server/plugin/sandadmin/src/Module/Org/PostService.php',
            'admin-web/src/api/v1/posts.ts',
            'admin-web/src/pages/org/posts/PostsPage.tsx',
        ];
        if ($this->allExist($root, $postHits)) {
            $caps[] = 'crud_sample:post';
            $postSource = (string) file_get_contents($root . '/server/plugin/sandadmin/src/Module/Org/PostService.php');
            if (str_contains($postSource, 'user_count')) {
                $caps[] = 'crud_sample:post-user-count';
            }
        }
        $noticeHits = [
            'server/plugin/sandadmin/src/Module/Announcement/AnnouncementService.php',
            'admin-web/src/pages/data/AnnouncementsPage.tsx',
        ];
        if ($this->allExist($root, $noticeHits)) {
            $caps[] = 'crud_sample:announcement';
        }
        if (is_file($contractFile) && str_contains((string) file_get_contents($contractFile), 'path: /data/notice')) {
            $caps[] = 'crud_sample:notice-cross-name';
        }
        if ($plugins !== []) {
            $caps[] = 'plugins:readonly';
        }

        sort($dirtyFiles, SORT_STRING);
        foreach ($dirtyFiles as $path) {
            $caps[] = 'drift:dirty:' . $path;
        }

        $score = 5 - count(array_unique($missing)) - min(2, count(array_unique($invalid)));
        $level = $score >= 5 ? 'high' : ($score >= 3 ? 'medium' : 'low');
        $caps[] = 'confidence:' . $level;

        return array_values(array_unique($caps));
    }

    /**
     * @param list<string> $paths
     */
    private function allExist(string $root, array $paths): bool
    {
        foreach ($paths as $path) {
            if (!is_file($root . '/' . $path)) {
                return false;
            }
        }

        return true;
    }
}
