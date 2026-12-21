<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Workspace;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Security\PathGuard;

/**
 * Git 工作区基线采集、摘要核验与提交状态检测。
 */
final readonly class WorkspaceBaseline
{
    public function __construct(
        private PathGuard $pathGuard,
    ) {
    }

    /**
     * 采集当前工作区 Git 基线及指定路径集合的 SHA256 摘要。
     *
     * @param list<string> $paths
     */
    public function capture(array $paths = []): WorkspaceSnapshot
    {
        $repoRoot = $this->pathGuard->policy()->repoRoot;
        $branch = trim($this->runGit(['rev-parse', '--abbrev-ref', 'HEAD']));
        $headCommit = trim($this->runGit(['rev-parse', 'HEAD']));
        $statusRaw = $this->runGit(['status', '--porcelain']);

        $dirtyFiles = [];
        foreach (explode("\n", $statusRaw) as $line) {
            if ($line === '') {
                continue;
            }
            $file = trim(substr($line, 3));
            if ($file !== '') {
                $dirtyFiles[] = $file;
            }
        }

        return new WorkspaceSnapshot(
            repoRoot: $repoRoot,
            branch: $branch,
            headCommit: $headCommit,
            dirtyFiles: $dirtyFiles,
            fileDigests: $this->digestPaths($paths),
        );
    }

    /**
     * 计算一组相对路径当前在磁盘上的 SHA256 摘要（不存在记为 null）。
     *
     * @param list<string> $paths
     *
     * @return array<string, ?string>
     */
    public function digestPaths(array $paths): array
    {
        $digests = [];
        foreach ($paths as $rawPath) {
            $normalized = $this->pathGuard->normalize($rawPath);
            $absPath = $this->pathGuard->resolveForRead($normalized);
            if (!is_file($absPath)) {
                $digests[$normalized] = null;
                continue;
            }
            $hash = hash_file('sha256', $absPath);
            if ($hash === false) {
                throw new CrudMcpException(
                    ErrorCode::SECURITY_PATH_DENIED,
                    '无法计算文件 SHA256 摘要',
                    ['path' => $normalized],
                );
            }
            $digests[$normalized] = $hash;
        }

        return $digests;
    }

    /**
     * 核验磁盘上的 read_set / write_set 摘要与预期基线完全一致。
     *
     * @param array<string, ?string> $expectedDigests
     */
    public function verifyDigests(array $expectedDigests): void
    {
        if ($expectedDigests === []) {
            return;
        }

        $currentDigests = $this->digestPaths(array_keys($expectedDigests));
        $drifted = [];
        foreach ($expectedDigests as $path => $expectedHash) {
            $normalized = $this->pathGuard->normalize($path);
            $currentHash = $currentDigests[$normalized] ?? null;
            if ($currentHash !== $expectedHash) {
                $drifted[] = $normalized;
            }
        }

        if ($drifted !== []) {
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_DRIFT_DETECTED,
                '工作区基线文件已发生变更，拒绝继续执行事务',
                ['drifted_files' => $drifted],
            );
        }
    }

    /**
     * 检测相对 baseHead 之后，目标路径集合是否已经进入 Git 提交历史。
     * 若已提交则返回当前 HEAD SHA；未提交则返回 null。
     *
     * @param list<string> $targetPaths
     */
    public function detectCommittedHead(string $baseHead, array $targetPaths): ?string
    {
        $currentHead = trim($this->runGit(['rev-parse', 'HEAD']));
        if ($baseHead === '' || $currentHead === $baseHead) {
            return null;
        }

        $diffRaw = $this->runGit(['diff', '--name-only', $baseHead . '..' . $currentHead]);
        $committed = [];
        foreach (explode("\n", $diffRaw) as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $committed[$trimmed] = true;
            }
        }

        foreach ($targetPaths as $path) {
            $normalized = $this->pathGuard->normalize($path);
            if (isset($committed[$normalized])) {
                return $currentHead;
            }
        }

        return null;
    }

    /**
     * @param list<string> $args
     */
    private function runGit(array $args): string
    {
        $repoRoot = $this->pathGuard->policy()->repoRoot;
        $command = array_merge(['git', '-C', $repoRoot], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, $repoRoot);
        if (!is_resource($process)) {
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_GIT_FAILED,
                '无法启动 git 子进程',
                ['args' => $args],
            );
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new CrudMcpException(
                ErrorCode::WORKSPACE_GIT_FAILED,
                'git 命令执行失败',
                [
                    'args' => $args,
                    'exit_code' => $exitCode,
                    'stderr' => trim($stderr === false ? '' : $stderr),
                ],
            );
        }

        return $stdout === false ? '' : $stdout;
    }
}
