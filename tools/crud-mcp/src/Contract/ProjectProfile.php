<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Contract;

/**
 * 冻结的项目探测画像 DTO。
 */
final readonly class ProjectProfile
{
    /**
     * @param list<string> $publishedMigrations
     * @param list<string> $pluginDirs
     * @param list<string> $capabilities
     */
    public function __construct(
        public string $repoRoot,
        public string $branch,
        public string $headCommit,
        public string $backendRoot,
        public string $frontendRoot,
        public string $contractPath,
        public string $migrationsDir,
        public array $publishedMigrations,
        public array $pluginDirs,
        public array $capabilities,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'repo_root' => $this->repoRoot,
            'branch' => $this->branch,
            'head_commit' => $this->headCommit,
            'backend_root' => $this->backendRoot,
            'frontend_root' => $this->frontendRoot,
            'contract_path' => $this->contractPath,
            'migrations_dir' => $this->migrationsDir,
            'published_migrations' => $this->publishedMigrations,
            'plugin_dirs' => $this->pluginDirs,
            'capabilities' => $this->capabilities,
        ];
    }
}
