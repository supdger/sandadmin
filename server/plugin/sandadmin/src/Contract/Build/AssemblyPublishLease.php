<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/**
 * 装配发布租约。互斥文件只保护租约台账的读写；真正进入发布临界区的是
 * owner + fence_token + expires_at 三元组，最终切指针前必须重新核对该三元组。
 */
final class AssemblyPublishLease
{
    /** @var resource|null */
    private $commitHandle = null;

    private function __construct(
        public readonly string $assemblyRoot,
        public readonly string $owner,
        public readonly int $fenceToken,
        public readonly float $expiresAt,
    ) {
    }

    public static function acquire(string $assemblyRoot, float $ttlSeconds = 30.0): self
    {
        if ($ttlSeconds <= 0) {
            throw new \RuntimeException('发布租约时长必须大于零');
        }
        $root = rtrim($assemblyRoot, '/');
        $lockDir = self::lockDir($root);
        self::assertReadableLockDir($lockDir);

        $handle = fopen($lockDir . '/mutex', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('无法取得发布租约互斥锁');
        }
        try {
            $leaseFile = self::leaseFile($root);
            $current = self::readState($leaseFile);
            $now = microtime(true);
            if ($current !== null && $current['expires_at'] > $now && !self::isDeadLocalOwner($current)) {
                throw new \RuntimeException('ASSEMBLY_LEASE_BUSY: 已有发布者持有装配发布租约');
            }

            $host = gethostname();
            $hostName = is_string($host) && $host !== '' ? $host : 'localhost';
            $pid = getmypid();
            $lease = new self(
                assemblyRoot: $root,
                owner: $hostName . '-' . $pid . '-' . bin2hex(random_bytes(8)),
                fenceToken: ($current['fence_token'] ?? 0) + 1,
                expiresAt: $now + $ttlSeconds,
            );
            self::writeState($leaseFile, [
                'owner' => $lease->owner,
                'fence_token' => $lease->fenceToken,
                'expires_at' => $lease->expiresAt,
                'host' => $hostName,
                'pid' => is_int($pid) ? $pid : 0,
            ]);

            return $lease;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** 核对该租约仍是台账里的最新 owner/fence，且尚未过期。 */
    public static function assertValid(self $lease): void
    {
        $lockDir = self::lockDir($lease->assemblyRoot);
        $handle = fopen($lockDir . '/mutex', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('ASSEMBLY_LEASE_LOST: 无法复核发布租约');
        }
        try {
            $current = self::readState(self::leaseFile($lease->assemblyRoot));
            if ($current === null
                || $current['owner'] !== $lease->owner
                || $current['fence_token'] !== $lease->fenceToken
                || $current['expires_at'] !== $lease->expiresAt
                || $current['expires_at'] <= microtime(true)) {
                throw new \RuntimeException('ASSEMBLY_LEASE_LOST: 发布租约已失效或被更高 fencing token 接管');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 进入最终提交临界区。调用方必须配对调用 endCommit()；
     * 锁从复核 fencing 状态一直持到指针写入结束，消除接管竞态窗口。
     */
    public function beginCommit(): void
    {
        if ($this->commitHandle !== null) {
            throw new \RuntimeException('ASSEMBLY_LEASE_LOST: 发布租约提交临界区不可重入');
        }
        $handle = fopen(self::lockDir($this->assemblyRoot) . '/mutex', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('ASSEMBLY_LEASE_LOST: 无法复核发布租约');
        }
        try {
            $current = self::readState(self::leaseFile($this->assemblyRoot));
            if ($current === null
                || $current['owner'] !== $this->owner
                || $current['fence_token'] !== $this->fenceToken
                || $current['expires_at'] !== $this->expiresAt
                || $current['expires_at'] <= microtime(true)) {
                throw new \RuntimeException('ASSEMBLY_LEASE_LOST: 发布租约已失效或被更高 fencing token 接管');
            }
            $this->commitHandle = $handle;
        } catch (\Throwable $error) {
            flock($handle, LOCK_UN);
            fclose($handle);
            throw $error;
        }
    }

    /** 离开最终提交临界区；只负责释放 beginCommit() 持有的互斥锁。 */
    public function endCommit(): void
    {
        if ($this->commitHandle === null) {
            return;
        }
        flock($this->commitHandle, LOCK_UN);
        fclose($this->commitHandle);
        $this->commitHandle = null;
    }

    /** 释放仍归自己所有的租约；已被接管时静默离开。 */
    public function release(): void
    {
        $lockDir = self::lockDir($this->assemblyRoot);
        $handle = @fopen($lockDir . '/mutex', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            return;
        }
        try {
            $leaseFile = self::leaseFile($this->assemblyRoot);
            $current = self::readState($leaseFile);
            if ($current !== null
                && $current['owner'] === $this->owner
                && $current['fence_token'] === $this->fenceToken) {
                $current['expires_at'] = 0.0;
                self::writeState($leaseFile, $current);
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return array{owner: string, fence_token: int, expires_at: float, host?: string, pid?: int}|null */
    private static function readState(string $leaseFile): ?array
    {
        if (!is_file($leaseFile)) {
            return null;
        }
        $raw = @file_get_contents($leaseFile);
        if (!is_string($raw)) {
            throw new \RuntimeException('发布租约台账不可读');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('发布租约台账格式非法');
        }
        $owner = $decoded['owner'] ?? null;
        $fence = $decoded['fence_token'] ?? null;
        $expires = $decoded['expires_at'] ?? null;
        if (!is_string($owner) || !is_int($fence) || (!is_float($expires) && !is_int($expires))) {
            throw new \RuntimeException('发布租约台账缺少有效字段');
        }
        $state = ['owner' => $owner, 'fence_token' => $fence, 'expires_at' => (float) $expires];
        if (is_string($decoded['host'] ?? null) && $decoded['host'] !== '') {
            $state['host'] = $decoded['host'];
        }
        if (is_int($decoded['pid'] ?? null) && $decoded['pid'] > 0) {
            $state['pid'] = $decoded['pid'];
        }

        return $state;
    }

    /**
     * 同机原持锁进程若已被强制终止（ESRCH），允许新发布者按更高 fence_token 接管，
     * 避免升级中断后安全重试被已死进程的租约阻塞。
     *
     * @param array{owner: string, fence_token: int, expires_at: float, host?: string, pid?: int} $state
     */
    private static function isDeadLocalOwner(array $state): bool
    {
        if (!isset($state['host'], $state['pid']) || !function_exists('posix_kill') || !function_exists('posix_get_last_error')) {
            return false;
        }
        $host = gethostname();
        if (!is_string($host) || $host === '' || $state['host'] !== $host) {
            return false;
        }
        $pid = $state['pid'];
        if ($pid <= 0 || $pid === getmypid()) {
            return false;
        }
        if (@posix_kill($pid, 0)) {
            return false;
        }

        return posix_get_last_error() === 3;
    }

    /** @param array{owner: string, fence_token: int, expires_at: float, host?: string, pid?: int} $state */
    private static function writeState(string $leaseFile, array $state): void
    {
        $encoded = json_encode($state, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new \RuntimeException('发布租约台账编码失败');
        }
        $stage = dirname($leaseFile) . '/lease.stage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_put_contents($stage, $encoded . "\n", LOCK_EX) === false) {
            @unlink($stage);
            throw new \RuntimeException('发布租约台账写入失败');
        }
        if (!rename($stage, $leaseFile)) {
            @unlink($stage);
            throw new \RuntimeException('发布租约台账原子落位失败');
        }
    }

    /**
     * 装配根已在 Webman 配置扫描树外；0755 只为兼容部署账号与服务账号
     * 共同排查发布状态。历史 0700 目录在下次发布时原地修正。
     */
    private static function assertReadableLockDir(string $lockDir): void
    {
        if (!is_dir($lockDir) && !mkdir($lockDir, 0o755, true) && !is_dir($lockDir)) {
            throw new \RuntimeException('无法创建发布租约目录：' . $lockDir);
        }
        if (is_link($lockDir)) {
            throw new \RuntimeException('发布租约目录禁止符号链接：' . $lockDir);
        }
        clearstatcache(true, $lockDir);
        $mode = fileperms($lockDir);
        if (is_int($mode) && ($mode & 0o777) !== 0o755 && !@chmod($lockDir, 0o755)) {
            throw new \RuntimeException('发布租约目录权限必须可修正为 0755：' . $lockDir);
        }
    }

    private static function lockDir(string $assemblyRoot): string
    {
        return $assemblyRoot . '/.publish';
    }

    private static function leaseFile(string $assemblyRoot): string
    {
        return self::lockDir($assemblyRoot) . '/lease.json';
    }
}
