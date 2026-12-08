<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

/**
 * 常驻进程配置副本。只缓存已登记配置，不放请求参数或身份；
 * 首次读取记录版本号，之后由定时刷新统一比对；clear 后不得残留任何键值。
 *
 * @phpstan-import-type ConfigValue from ConfigRule
 */
final class MemoryConfigCache implements \Countable
{
    /** @var array<string, ConfigValue> */
    private array $values = [];

    /** @var array<string, string> */
    private array $stamps = [];

    /** @var array<string, array{key: string, org_key: ?string}> */
    private array $keys = [];

    /** @return ConfigValue */
    public function read(ConfigCenter $center, string $key, ?string $orgKey = null): mixed
    {
        if (!$center->isHot($key)) {
            return $center->get($key, $orgKey);
        }
        $cacheKey = $this->cacheKey($key, $orgKey);
        if (!array_key_exists($cacheKey, $this->values)) {
            $stamp = $center->versionStamp($orgKey);
            $this->values[$cacheKey] = $center->get($key, $orgKey);
            $this->stamps[$cacheKey] = $stamp;
            $this->keys[$cacheKey] = ['key' => $key, 'org_key' => $orgKey];
        }

        return $this->values[$cacheKey];
    }

    /** @return list<array{key: string, org_key: ?string}> */
    public function listKeys(): array
    {
        return array_values($this->keys);
    }

    public function refresh(ConfigCenter $center, string $key, ?string $orgKey = null): bool
    {
        if (!$center->isHot($key)) {
            return false;
        }
        $cacheKey = $this->cacheKey($key, $orgKey);
        $stamp = $center->versionStamp($orgKey);
        if (($this->stamps[$cacheKey] ?? null) === $stamp) {
            return false;
        }
        try {
            $value = $center->get($key, $orgKey);
        } catch (ConfigException $error) {
            if (!$error->isMissingValue) {
                throw $error;
            }
            $changed = array_key_exists($cacheKey, $this->values);
            unset($this->values[$cacheKey]);
            $this->stamps[$cacheKey] = $stamp;
            $this->keys[$cacheKey] = ['key' => $key, 'org_key' => $orgKey];

            return $changed;
        }
        $this->values[$cacheKey] = $value;
        $this->stamps[$cacheKey] = $stamp;
        $this->keys[$cacheKey] = ['key' => $key, 'org_key' => $orgKey];

        return true;
    }

    public function clear(): void
    {
        $this->values = [];
        $this->stamps = [];
        $this->keys = [];
    }

    public function count(): int
    {
        return count($this->values);
    }

    private function cacheKey(string $key, ?string $orgKey): string
    {
        $scope = $orgKey === null ? 'platform' : 'org/' . $orgKey;

        return $scope . "\x1F" . $key;
    }
}
