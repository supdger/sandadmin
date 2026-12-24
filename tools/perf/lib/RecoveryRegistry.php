<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

require_once __DIR__ . '/Redactor.php';

/** 故障恢复登记：必须先落盘，再注入故障；只有恢复探测成功后才允许清除标记。 */
final class RecoveryRegistry
{
    private bool $cleared = false;

    /**
     * @param array<string,mixed> $action
     */
    private function __construct(
        public readonly string $path,
        public readonly string $drill,
        public readonly array $action,
    ) {
    }

    /** @param array<string,mixed> $action */
    public static function register(string $directory, string $drill, array $action): self
    {
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建恢复登记目录');
        }
        $safeDrill = preg_replace('/[^a-z0-9_-]+/i', '-', $drill) ?: 'drill';
        $path = rtrim($directory, '/') . '/recovery-' . strtolower($safeDrill) . '-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json';
        $registry = new self($path, $drill, $action);
        $registry->persist('registered');

        return $registry;
    }

    public function persist(string $state): void
    {
        $payload = Redactor::data([
            'schema_version' => 1,
            'state' => $state,
            'drill' => $this->drill,
            'action' => $this->action,
            'pid' => getmypid(),
            'update_time' => gmdate('c'),
        ]);
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        $temporary = tempnam(dirname($this->path), '.recovery-write-');
        if (!is_string($temporary) || file_put_contents($temporary, $json) === false || !rename($temporary, $this->path)) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
            throw new \RuntimeException('恢复登记写入失败：' . $this->path);
        }
        $this->cleared = false;
    }

    public function complete(): void
    {
        if (is_file($this->path) && !unlink($this->path)) {
            throw new \RuntimeException('恢复标记清除失败：' . $this->path);
        }
        $this->cleared = true;
    }

    public function cleared(): bool
    {
        return $this->cleared && !is_file($this->path);
    }
}
