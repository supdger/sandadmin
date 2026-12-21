<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Security;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 可信仓库根与路径安全策略配置。
 */
final readonly class PathPolicy
{
    /** @var list<string> */
    public const array DEFAULT_FORBIDDEN_PREFIXES = [
        'vendor/',
        'server/vendor/',
        'node_modules/',
        '.git/',
        'tools/',
        '.agents/',
    ];

    /** @var list<string> */
    public const array DEFAULT_FORBIDDEN_EXACT = [
        '.env',
        'AGENTS.md',
        'server/composer.json',
        'server/composer.lock',
        'composer.json',
        'composer.lock',
    ];

    public string $repoRoot;

    /** @var list<string> */
    public array $forbiddenPrefixes;

    /** @var list<string> */
    public array $forbiddenExact;

    /** @var list<string> */
    public array $publishedMigrations;

    /**
     * @param list<string>      $publishedMigrations
     * @param list<string>|null $forbiddenPrefixes
     * @param list<string>|null $forbiddenExact
     */
    public function __construct(
        string $repoRoot,
        array $publishedMigrations = [],
        ?array $forbiddenPrefixes = null,
        ?array $forbiddenExact = null,
    ) {
        $resolved = realpath($repoRoot);
        if ($resolved === false || !is_dir($resolved)) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '可信仓库根目录不存在或无法解析',
                ['repo_root' => $repoRoot],
            );
        }

        $this->repoRoot = rtrim(str_replace('\\', '/', $resolved), '/');
        $this->forbiddenPrefixes = $forbiddenPrefixes ?? self::DEFAULT_FORBIDDEN_PREFIXES;
        $this->forbiddenExact = $forbiddenExact ?? self::DEFAULT_FORBIDDEN_EXACT;

        $normalized = [];
        foreach ($publishedMigrations as $migration) {
            $clean = ltrim(str_replace('\\', '/', trim($migration)), '/');
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }
        $this->publishedMigrations = array_values(array_unique($normalized));
    }

    public function isPublishedMigration(string $relativePath): bool
    {
        $lower = strtolower($relativePath);
        foreach ($this->publishedMigrations as $migration) {
            if (strtolower($migration) === $lower) {
                return true;
            }
        }
        return false;
    }

    public function isForbiddenPlugin(string $relativePath): bool
    {
        $lower = strtolower($relativePath);
        if (!str_starts_with($lower, 'server/plugin/')) {
            return false;
        }
        $rest = substr($lower, strlen('server/plugin/'));
        if ($rest === '' || $rest === 'readme.md') {
            return true;
        }
        return !str_starts_with($rest, 'sandadmin/');
    }

    public function isForbiddenPath(string $relativePath): bool
    {
        $lower = strtolower($relativePath);

        foreach ($this->forbiddenExact as $exact) {
            if ($lower === strtolower($exact)) {
                return true;
            }
        }

        foreach ($this->forbiddenPrefixes as $prefix) {
            $prefixLower = strtolower($prefix);
            $trimmed = rtrim($prefixLower, '/');
            if ($lower === $trimmed || str_starts_with($lower, $prefixLower)) {
                return true;
            }
        }

        // 禁止任意层级的 .env / .env.* 与 vendor 目录
        $segments = explode('/', $lower);
        foreach ($segments as $segment) {
            if ($segment === '.env' || str_starts_with($segment, '.env.')) {
                return true;
            }
            if ($segment === 'vendor' || $segment === '.git') {
                return true;
            }
        }

        return false;
    }
}
