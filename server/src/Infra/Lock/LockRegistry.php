<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 锁登记表：config/locks.php 编译期配置的内存映像。登记上限 128 条；
 * 运行期没有按请求注册权限，同名重复登记、后端漂移、未登记资源一律拒绝。
 * 精确键之外支持以 '*' 结尾的前缀登记（仅 cache.rebuild:* 一类模式资源），
 * 前缀条目同样锁死后端，运行期不得把同一前缀改挂到别的后端。
 */
final class LockRegistry
{
    private const MAX_ENTRIES = 128;

    /** @var array<string, LockResource> 精确登记 */
    private readonly array $exact;

    /** @var array<string, LockResource> 前缀登记（键前缀不含星号 => 资源样板） */
    private readonly array $prefix;

    /**
     * @param array<string, LockResource> $exact
     * @param array<string, LockResource> $prefix
     */
    private function __construct(array $exact, array $prefix)
    {
        $this->exact = $exact;
        $this->prefix = $prefix;
    }

    /**
     * @param array<array-key, mixed> $entries config/locks.php 的 resources 块
     */
    public static function fromArray(array $entries): self
    {
        if (count($entries) > self::MAX_ENTRIES) {
            throw new \InvalidArgumentException('锁登记超过 128 条上限');
        }
        $exact = [];
        $prefix = [];
        foreach ($entries as $key => $entry) {
            if (!is_string($key) || !is_array($entry)) {
                throw new \InvalidArgumentException('锁登记条目形状非法');
            }
            $backend = $entry['backend'] ?? null;
            if (!is_string($backend)) {
                throw new \InvalidArgumentException('锁登记缺少后端：' . $key);
            }
            $isPrefix = str_ends_with($key, '*');
            $resourceKey = $isPrefix ? substr($key, 0, -1) : $key;
            if ($isPrefix && preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*[.:]$/', $resourceKey) !== 1) {
                // 前缀样板必须是小写蛇形片段加冒号或点收尾；运行键 = 前缀 + 摘要后缀
                throw new \InvalidArgumentException('锁前缀登记键非法：' . $key);
            }
            $resource = LockResource::create($isPrefix ? $resourceKey : $key, $backend);
            if ($isPrefix) {
                if (isset($prefix[$resourceKey])) {
                    throw new \InvalidArgumentException('锁前缀重复登记：' . $key);
                }
                $prefix[$resourceKey] = $resource;
            } else {
                if (isset($exact[$key])) {
                    throw new \InvalidArgumentException('锁资源重复登记：' . $key);
                }
                $exact[$key] = $resource;
            }
        }

        return new self($exact, $prefix);
    }

    /**
     * 取登记资源；未登记即拒绝。同名资源只认登记后端，
     * 调用方不得用另一后端的锁实现承接同一资源。
     */
    public function resource(string $key): LockResource
    {
        if (isset($this->exact[$key])) {
            return $this->exact[$key];
        }
        foreach ($this->prefix as $prefixKey => $resource) {
            if (str_starts_with($key, $prefixKey) && strlen($key) > strlen($prefixKey)) {
                return LockResource::create($this->normalizePrefixedKey($key), $resource->backend());
            }
        }

        throw new LockUnavailable('unregistered', '未登记的锁资源：' . $key);
    }

    public function has(string $key): bool
    {
        if (isset($this->exact[$key])) {
            return true;
        }
        foreach (array_keys($this->prefix) as $prefixKey) {
            if (str_starts_with($key, (string) $prefixKey) && strlen($key) > strlen((string) $prefixKey)) {
                return true;
            }
        }

        return false;
    }

    /** 前缀资源的运行键带进位后缀（如摘要），键字符集与长度仍按 128 收紧。 */
    private function normalizePrefixedKey(string $key): string
    {
        if (strlen($key) > 128 || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]*$/', $key) !== 1) {
            throw new LockUnavailable('unregistered', '锁资源键非法：' . $key);
        }

        return $key;
    }
}
