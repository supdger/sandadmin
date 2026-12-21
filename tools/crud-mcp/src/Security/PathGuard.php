<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Security;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;

/**
 * 路径、符号链接、硬链接与大小写碰撞安全守卫。
 */
final readonly class PathGuard
{
    public function __construct(
        private PathPolicy $policy,
    ) {
    }

    public function policy(): PathPolicy
    {
        return $this->policy;
    }

    /**
     * 规范化相对路径，阻断绝对路径、路径穿越与控制字符。
     */
    public function normalize(string $rawPath): string
    {
        if ($rawPath === '' || trim($rawPath) === '') {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '路径不能为空',
                ['path' => $rawPath],
            );
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '路径包含非法控制字符或 NUL 字节',
                ['path' => $rawPath],
            );
        }

        $unified = str_replace('\\', '/', $rawPath);

        // 拒绝 Unix 绝对路径、UNC 路径以及 Windows 盘符绝对路径
        if (
            str_starts_with($unified, '/')
            || preg_match('/^[A-Za-z]:/', $unified) === 1
        ) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '禁止使用绝对路径',
                ['path' => $rawPath],
            );
        }

        $parts = explode('/', $unified);
        $clean = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_PATH_DENIED,
                    '路径包含非法空段或当前目录段',
                    ['path' => $rawPath],
                );
            }
            if ($part === '..') {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_PATH_DENIED,
                    '禁止包含上级目录穿越段 (..)',
                    ['path' => $rawPath],
                );
            }
            $clean[] = $part;
        }

        return implode('/', $clean);
    }

    /**
     * 校验单个目标相对路径并解析为仓库内可信绝对路径。
     *
     * @param list<string>|null $allowedPaths 逐文件白名单；非 null 时必须精确命中
     */
    public function resolveForWrite(string $rawPath, ?array $allowedPaths = null): string
    {
        $relative = $this->normalize($rawPath);

        if ($this->policy->isPublishedMigration($relative)) {
            throw new CrudMcpException(
                ErrorCode::TX_MIGRATION_IMMUTABLE,
                '禁止修改或删除已发布迁移文件',
                ['path' => $relative],
            );
        }

        if ($this->policy->isForbiddenPlugin($relative)) {
            throw new CrudMcpException(
                ErrorCode::TX_PLUGIN_CHANGE_DENIED,
                '禁止修改非宿主插件目录文件',
                ['path' => $relative],
            );
        }

        if ($this->policy->isForbiddenPath($relative)) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '目标路径命中安全禁止名单',
                ['path' => $relative],
            );
        }

        if ($allowedPaths !== null && !$this->inAllowedPaths($relative, $allowedPaths)) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_WHITELIST_DENIED,
                '目标路径不在逐文件写入白名单内',
                ['path' => $relative],
            );
        }

        return $this->verifyFilesystemPath($relative);
    }

    /**
     * 校验只读路径（仍阻断绝对路径、穿越、symlink 逃逸，但不受写入白名单限制）。
     */
    public function resolveForRead(string $rawPath): string
    {
        $relative = $this->normalize($rawPath);
        return $this->verifyFilesystemPath($relative, checkHardlink: false);
    }

    /**
     * 校验一批相对路径之间不存在大小写碰撞。
     *
     * @param list<string> $paths
     */
    public function assertNoCaseCollisions(array $paths): void
    {
        $seen = [];
        foreach ($paths as $rawPath) {
            $relative = $this->normalize($rawPath);
            $lower = strtolower($relative);
            if (isset($seen[$lower]) && $seen[$lower] !== $relative) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_CASE_COLLISION,
                    '写入集合内部存在大小写碰撞路径',
                    ['first' => $seen[$lower], 'second' => $relative],
                );
            }
            $seen[$lower] = $relative;
        }
    }

    /**
     * @param list<string> $allowedPaths
     */
    private function inAllowedPaths(string $relative, array $allowedPaths): bool
    {
        foreach ($allowedPaths as $allowed) {
            if ($this->normalize($allowed) === $relative) {
                return true;
            }
        }
        return false;
    }

    private function verifyFilesystemPath(string $relative, bool $checkHardlink = true): string
    {
        $repoRoot = $this->policy->repoRoot;
        $segments = explode('/', $relative);
        $current = $repoRoot;

        foreach ($segments as $segment) {
            if (is_dir($current)) {
                $this->checkDirCaseCollision($current, $segment, $relative);
            }

            $next = $current . '/' . $segment;

            if (is_link($next)) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_SYMLINK_ESCAPE,
                    '路径链路包含符号链接，拒绝访问',
                    ['path' => $relative, 'link' => $next],
                );
            }

            if (file_exists($next)) {
                $resolved = realpath($next);
                if ($resolved === false || !$this->isWithinRoot($resolved, $repoRoot)) {
                    throw new CrudMcpException(
                        ErrorCode::SECURITY_SYMLINK_ESCAPE,
                        '解析后的真实路径逃逸出可信仓库根目录',
                        ['path' => $relative, 'resolved' => $resolved === false ? null : $resolved],
                    );
                }
            }

            $current = $next;
        }

        if ($checkHardlink && is_file($current)) {
            $stat = @lstat($current);
            if ($stat === false) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_PATH_DENIED,
                    '无法读取目标文件元数据',
                    ['path' => $relative],
                );
            }
            if ($stat['nlink'] > 1) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_HARDLINK_DENIED,
                    '检测到硬链接文件，禁止写入或覆盖',
                    ['path' => $relative, 'nlink' => $stat['nlink']],
                );
            }
        }

        return $current;
    }

    private function checkDirCaseCollision(string $dir, string $segment, string $fullRelative): void
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }

        $targetLower = strtolower($segment);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($entry !== $segment && strtolower($entry) === $targetLower) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_CASE_COLLISION,
                    '目录中存在仅大小写不同的碰撞文件或目录',
                    ['path' => $fullRelative, 'existing' => $entry, 'requested' => $segment],
                );
            }
        }
    }

    private function isWithinRoot(string $resolved, string $repoRoot): bool
    {
        $cleanResolved = rtrim(str_replace('\\', '/', $resolved), '/');
        if ($cleanResolved === $repoRoot) {
            return true;
        }
        return str_starts_with($cleanResolved, $repoRoot . '/');
    }
}
