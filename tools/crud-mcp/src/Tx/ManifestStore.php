<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tx;

use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\RunManifest;

/**
 * 运行清单与 before/after 文件快照持久化存储。
 */
final readonly class ManifestStore
{
    public function __construct(
        private string $stateDir,
        private AtomicWriter $writer = new AtomicWriter(),
    ) {
    }

    public function manifestPath(string $runId): string
    {
        $this->assertSafeRunId($runId);
        return $this->runDir($runId) . '/manifest.json';
    }

    public function save(RunManifest $manifest): string
    {
        $path = $this->manifestPath($manifest->runId);
        $encoded = json_encode(
            $manifest->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (!is_string($encoded)) {
            throw new CrudMcpException(
                ErrorCode::TX_APPLY_FAILED,
                '运行清单 JSON 序列化失败',
                ['run_id' => $manifest->runId],
            );
        }

        $this->writer->write($path, $encoded . "\n");
        return $path;
    }

    public function load(string $runId): ?RunManifest
    {
        $path = $this->manifestPath($runId);
        if (!is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw)) {
            throw new CrudMcpException(
                ErrorCode::ROLLBACK_FAILED,
                '无法读取运行清单文件',
                ['manifest_path' => $path],
            );
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new CrudMcpException(
                ErrorCode::ROLLBACK_FAILED,
                '运行清单 JSON 格式损坏',
                ['manifest_path' => $path],
            );
        }

        /** @var array<string, mixed> $decoded */
        return RunManifest::fromArray($decoded);
    }

    /**
     * 按 planId 查找已成功应用的运行清单（用于幂等重复 apply）。
     */
    public function findAppliedByPlan(string $planId): ?RunManifest
    {
        $runsRoot = $this->runsRoot();
        if (!is_dir($runsRoot)) {
            return null;
        }

        $entries = @scandir($runsRoot);
        if ($entries === false) {
            return null;
        }

        $matched = null;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $file = $runsRoot . '/' . $entry . '/manifest.json';
            if (!is_file($file)) {
                continue;
            }
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            /** @var array<string, mixed> $decoded */
            $manifest = RunManifest::fromArray($decoded);
            if ($manifest->planId === $planId && $manifest->status === RunManifest::STATUS_APPLIED) {
                if ($matched === null || $manifest->updateTime >= $matched->updateTime) {
                    $matched = $manifest;
                }
            }
        }

        return $matched;
    }

    /**
     * 写入 before 或 after 快照，返回相对 runDir 的快照路径。
     */
    public function writeSnapshot(string $runId, string $phase, string $relativePath, string $content): string
    {
        $this->assertSafeRunId($runId);
        if ($phase !== 'before' && $phase !== 'after') {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '无效的快照阶段名称',
                ['phase' => $phase],
            );
        }

        $key = hash('sha256', $relativePath) . '.blob';
        $relSnapshot = 'snapshots/' . $phase . '/' . $key;
        $absSnapshot = $this->runDir($runId) . '/' . $relSnapshot;
        $this->writer->write($absSnapshot, $content);

        return $relSnapshot;
    }

    public function readSnapshot(string $runId, string $relSnapshot): string
    {
        $this->assertSafeRunId($runId);
        if (str_contains($relSnapshot, '..') || str_starts_with($relSnapshot, '/')) {
            throw new CrudMcpException(
                ErrorCode::SECURITY_PATH_DENIED,
                '非法快照路径',
                ['snapshot' => $relSnapshot],
            );
        }

        $absSnapshot = $this->runDir($runId) . '/' . $relSnapshot;
        $content = @file_get_contents($absSnapshot);
        if (!is_string($content)) {
            throw new CrudMcpException(
                ErrorCode::ROLLBACK_FAILED,
                '快照文件丢失或无法读取',
                ['run_id' => $runId, 'snapshot' => $relSnapshot],
            );
        }

        return $content;
    }

    private function runsRoot(): string
    {
        return rtrim(str_replace('\\', '/', $this->stateDir), '/') . '/runs';
    }

    private function runDir(string $runId): string
    {
        return $this->runsRoot() . '/' . $runId;
    }

    private function assertSafeRunId(string $runId): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,80}$/', $runId) !== 1 || str_contains($runId, '..')) {
            throw new CrudMcpException(
                ErrorCode::INVALID_ARGUMENT,
                '非法的 run_id 格式',
                ['run_id' => $runId],
            );
        }
    }
}
