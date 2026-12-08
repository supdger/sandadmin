<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Psr\SimpleCache\CacheInterface;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgKeyException;
use Sandadmin\Domain\Tenancy\OrgKeyGuard;
use Sandadmin\Http\OrgContextStore;

/**
 * PSR-16 组织隔离装饰器：调用方只传业务键，逻辑键先补当前组织前缀并复核，
 * 再整体编码成不含 PSR-16 保留字符的物理键；直接传别的组织键会被当作内嵌
 * 组织段拒绝。每次访问都复核活动请求作用域，请求结束后持有的旧对象拒用。
 */
final class OrgScopedCache implements CacheInterface
{
    public function __construct(
        private readonly CacheInterface $inner,
        private readonly OrgContextInterface $org,
        private readonly ?OrgContextStore $orgContexts = null,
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
        OrgScopeGuard::requireActive($this->org, $this->orgContexts);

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
        OrgScopeGuard::requireActive($this->org, $this->orgContexts);
        $logicalKey = OrgKeyGuard::prepareCacheKey($this->org, $businessKey);

        return 'sandorg_' . rtrim(strtr(base64_encode($logicalKey), '+/', '-_'), '=');
    }
}
