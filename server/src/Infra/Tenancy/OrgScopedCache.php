<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Psr\SimpleCache\CacheInterface;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;

/**
 * PSR-16 组织隔离装饰器：调用方只传业务键，物理键统一补当前组织前缀；
 * 直接传别的组织键会被当作内嵌组织段拒绝。实例只能随请求/任务短期持有，
 * 不得放进进程级单例，否则组织上下文会跨请求串号。
 */
final class OrgScopedCache implements CacheInterface
{
    public function __construct(
        private readonly CacheInterface $inner,
        private readonly OrgContextInterface $org,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->inner->get($this->key($key), $default);
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        return $this->inner->set($this->key($key), $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->inner->delete($this->key($key));
    }

    /**
     * PSR-16 clear 没有键范围参数；底层实现无法证明只清当前组织时，
     * 唯一安全口径是拒放，绝不顺手清空其他组织。
     */
    public function clear(): bool
    {
        throw new OrgKeyException('组织隔离缓存不允许整仓清空');
    }

    /**
     * @param iterable<mixed> $keys
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $map = $this->keyMap($keys);
        $values = [];
        foreach ($this->inner->getMultiple(array_values($map), $default) as $scopedKey => $value) {
            $values[$scopedKey] = $value;
        }
        $result = [];
        foreach ($map as $businessKey => $scopedKey) {
            $result[$businessKey] = array_key_exists($scopedKey, $values) ? $values[$scopedKey] : $default;
        }

        return $result;
    }

    /** @param iterable<mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $scopedValues = [];
        foreach ($values as $businessKey => $value) {
            if (!is_string($businessKey)) {
                throw new OrgKeyException('缓存键必须是字符串');
            }
            $scopedValues[$this->key($businessKey)] = $value;
        }

        return $this->inner->setMultiple($scopedValues, $ttl);
    }

    /** @param iterable<mixed> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        return $this->inner->deleteMultiple(array_values($this->keyMap($keys)));
    }

    public function has(string $key): bool
    {
        return $this->inner->has($this->key($key));
    }

    /**
     * @param iterable<mixed> $keys
     * @return array<string, string> 业务键 => 物理键
     */
    private function keyMap(iterable $keys): array
    {
        $map = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new OrgKeyException('缓存键必须是字符串');
            }
            $map[$key] = $this->key($key);
        }

        return $map;
    }

    private function key(string $businessKey): string
    {
        return OrgKeyGuard::prepareCacheKey($this->org, $businessKey);
    }
}
