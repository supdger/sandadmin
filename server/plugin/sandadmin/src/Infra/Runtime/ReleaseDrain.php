<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Sandadmin\Module\Setup\SetupLayout;

/**
 * 本机发布摘流旗标。旗标只表达发布门，不是依赖就绪状态；
 * 文件不可读或形状非法时按摘流处理，避免探针在发布窗口误报可接流。
 */
final class ReleaseDrain
{
    private const VERSION = 1;

    private const ID_PATTERN = '/^[0-9a-f]{16,}$/';

    public function __construct(private readonly string $file)
    {
        if ($file === '') {
            throw new \InvalidArgumentException('发布摘流旗标路径不能为空');
        }
    }

    public static function fromConfig(): self
    {
        $file = function_exists('config') ? config('plugin.sandadmin.runtime.release_drain_file') : null;
        if (!is_string($file) || $file === '') {
            $file = function_exists('runtime_path')
                ? runtime_path() . '/release/drain.json'
                : SetupLayout::fromServerRoot((string) getcwd())->runtimePath('release/drain.json');
        }

        return new self($file);
    }

    public function path(): string
    {
        return $this->file;
    }

    /** 未过期且形状合法的旗标存在时禁止二次激活；过期旗标可覆盖。返回 expires_epoch_seconds。 */
    public function activate(string $drainId, int $ttlSeconds): int
    {
        if (!self::isValidId($drainId)) {
            throw new \InvalidArgumentException('发布摘流编号必须是至少 16 位小写十六进制');
        }
        if ($ttlSeconds <= 0) {
            throw new \InvalidArgumentException('发布摘流有效期必须是正整数秒');
        }
        if ($this->inspect()['kind'] === 'active') {
            throw new \RuntimeException('已有未过期的发布摘流旗标');
        }

        $createdEpochSeconds = time();
        $payload = json_encode([
            'version' => self::VERSION,
            'drain_id' => $drainId,
            'created_epoch_seconds' => $createdEpochSeconds,
            'expires_epoch_seconds' => $createdEpochSeconds + $ttlSeconds,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->writeAtomically($payload);

        return $createdEpochSeconds + $ttlSeconds;
    }

    /** 只按本次 drain_id 清理；身份不符、文件缺失或形状非法都返回 false。 */
    public function clear(string $drainId): bool
    {
        if (!self::isValidId($drainId)) {
            return false;
        }
        $state = $this->inspect();
        if ($state['drain_id'] !== $drainId || !is_file($this->file)) {
            return false;
        }

        return @unlink($this->file);
    }

    /** 只读判断；缺失或已过期为未摘流，不可读与形状非法按摘流处理。 */
    public function isDraining(): bool
    {
        $kind = $this->inspect()['kind'];

        return $kind === 'active' || $kind === 'invalid';
    }

    public static function isValidId(string $drainId): bool
    {
        return preg_match(self::ID_PATTERN, $drainId) === 1;
    }

    /**
     * expired 也带回合法 drain_id，便于发版脚本清理已过期的本次旗标。
     *
     * @return array{kind: 'missing'|'expired'|'invalid'|'active', drain_id: string|null}
     */
    private function inspect(): array
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file)) {
            return ['kind' => 'missing', 'drain_id' => null];
        }
        $raw = @file_get_contents($this->file);
        if ($raw === false) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }
        try {
            $row = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }
        if (!is_array($row)) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }

        $expiresEpochSeconds = $row['expires_epoch_seconds'] ?? null;
        if (!is_int($expiresEpochSeconds)) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }
        $rawId = $row['drain_id'] ?? null;
        $validId = is_string($rawId) && self::isValidId($rawId) ? $rawId : null;
        if ($expiresEpochSeconds <= time()) {
            return ['kind' => 'expired', 'drain_id' => $validId];
        }
        if (($row['version'] ?? null) !== self::VERSION || $validId === null) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }
        $createdEpochSeconds = $row['created_epoch_seconds'] ?? null;
        if (!is_int($createdEpochSeconds) || $createdEpochSeconds > $expiresEpochSeconds) {
            return ['kind' => 'invalid', 'drain_id' => null];
        }

        return ['kind' => 'active', 'drain_id' => $validId];
    }

    private function writeAtomically(string $payload): void
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('无法创建发布摘流旗标目录');
        }
        if (!@chmod($directory, 0700)) {
            throw new \RuntimeException('无法收紧发布摘流旗标目录权限');
        }

        $temporary = tempnam($directory, '.drain-');
        if ($temporary === false) {
            throw new \RuntimeException('无法创建发布摘流临时文件');
        }
        try {
            if (!@chmod($temporary, 0600)) {
                throw new \RuntimeException('无法收紧发布摘流旗标权限');
            }
            $written = file_put_contents($temporary, $payload, LOCK_EX);
            if ($written !== strlen($payload)) {
                throw new \RuntimeException('发布摘流旗标写入不完整');
            }
            if (!rename($temporary, $this->file)) {
                throw new \RuntimeException('发布摘流旗标原子替换失败');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }
}
