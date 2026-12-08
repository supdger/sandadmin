<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

use Sandadmin\Contract\KernelApi\KernelApiVersion;

/**
 * 语义化版本约束。支持精确版本、比较符、^、~、通配符、连字符区间与 || 分组；
 * 不接受预发布/构建元数据，插件生态的兼容判定保持可解释、可复算。
 */
final class SemverConstraint
{
    /** @var list<list<array{op: string, version: string}>> */
    private readonly array $groups;

    /** @param list<list<array{op: string, version: string}>> $groups */
    private function __construct(array $groups, private readonly string $source)
    {
        $this->groups = $groups;
    }

    public static function parse(string $constraint): self
    {
        $source = trim($constraint);
        if ($source === '') {
            throw new \InvalidArgumentException('版本约束不能为空');
        }
        $orGroups = preg_split('/\s*\|\|\s*/', $source);
        if ($orGroups === false) {
            throw new \InvalidArgumentException('版本约束无法解析：' . $constraint);
        }
        $groups = [];
        foreach ($orGroups as $orGroup) {
            $groups[] = self::parseGroup(trim($orGroup), $constraint);
        }

        return new self($groups, $source);
    }

    public static function isValid(string $constraint): bool
    {
        try {
            self::parse($constraint);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function satisfies(string $version): bool
    {
        if (!KernelApiVersion::isSemver($version)) {
            return false;
        }
        foreach ($this->groups as $group) {
            $matched = true;
            foreach ($group as $comparator) {
                if (!self::compare($version, $comparator['op'], $comparator['version'])) {
                    $matched = false;
                    break;
                }
            }
            if ($matched) {
                return true;
            }
        }

        return false;
    }

    public function source(): string
    {
        return $this->source;
    }

    /**
     * @return list<array{op: string, version: string}>
     */
    private static function parseGroup(string $group, string $source): array
    {
        if ($group === '') {
            throw new \InvalidArgumentException('版本约束存在空的 || 分组：' . $source);
        }
        if ($group === '*' || strtolower($group) === 'x') {
            return [];
        }

        $hyphen = self::hyphenComparators($group);
        if ($hyphen !== null) {
            return $hyphen;
        }

        $normalized = preg_replace('/(>=|<=|>|<|=)\s+/', '$1', $group);
        if (!is_string($normalized)) {
            throw new \InvalidArgumentException('版本约束无法解析：' . $source);
        }
        $tokens = preg_split('/[\s,]+/', trim($normalized));
        if ($tokens === false || $tokens === []) {
            throw new \InvalidArgumentException('版本约束无法解析：' . $source);
        }
        $comparators = [];
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            foreach (self::tokenComparators($token, $source) as $comparator) {
                $comparators[] = $comparator;
            }
        }
        if ($comparators === []) {
            throw new \InvalidArgumentException('版本约束没有有效条件：' . $source);
        }

        return $comparators;
    }

    /**
     * 连字符区间只接受两个完整语义化版本：1.2.0 - 1.9.9。
     * 上限按闭区间处理，与 npm/composer 常见写法一致。
     *
     * @return list<array{op: string, version: string}>|null
     */
    private static function hyphenComparators(string $group): ?array
    {
        if (preg_match('/^([^\s]+)\s+-\s+([^\s]+)$/', $group, $match) !== 1) {
            return null;
        }
        if (!KernelApiVersion::isSemver($match[1]) || !KernelApiVersion::isSemver($match[2])) {
            throw new \InvalidArgumentException('连字符区间端点必须是完整语义化版本：' . $group);
        }

        return [
            ['op' => '>=', 'version' => $match[1]],
            ['op' => '<=', 'version' => $match[2]],
        ];
    }

    /**
     * @return list<array{op: string, version: string}>
     */
    private static function tokenComparators(string $token, string $source): array
    {
        if (str_starts_with($token, '^')) {
            return self::caretComparators(substr($token, 1), $source);
        }
        if (str_starts_with($token, '~')) {
            return self::tildeComparators(substr($token, 1), $source);
        }
        if (preg_match('/^(>=|<=|>|<|=)?(.+)$/', $token, $match) !== 1) {
            throw new \InvalidArgumentException('版本约束无法解析：' . $source);
        }
        $op = $match[1] === '' ? '=' : $match[1];
        $version = $match[2];
        if (self::isWildcard($version)) {
            if ($op !== '=') {
                throw new \InvalidArgumentException('通配符不能和比较符混用：' . $token);
            }

            return self::wildcardComparators($version, $source);
        }
        if (!KernelApiVersion::isSemver($version)) {
            throw new \InvalidArgumentException('版本号不是严格语义化版本：' . $version);
        }
        if ($op === '=') {
            return [
                ['op' => '>=', 'version' => $version],
                ['op' => '<=', 'version' => $version],
            ];
        }

        return [['op' => $op, 'version' => $version]];
    }

    /** @return list<array{op: string, version: string}> */
    private static function caretComparators(string $version, string $source): array
    {
        $parts = self::partialParts($version, $source);
        $major = self::partAt($parts, 0) ?? 0;
        $minor = self::partAt($parts, 1);
        $patch = self::partAt($parts, 2);
        $lower = self::fullVersion($major, $minor ?? 0, $patch ?? 0);
        if ($major > 0) {
            $upper = self::fullVersion($major + 1, 0, 0);
        } elseif ($minor === null) {
            $upper = self::fullVersion(1, 0, 0);
        } elseif ($minor > 0) {
            $upper = self::fullVersion(0, $minor + 1, 0);
        } elseif ($patch !== null) {
            $upper = self::fullVersion(0, 0, $patch + 1);
        } else {
            $upper = self::fullVersion(0, 1, 0);
        }

        return [
            ['op' => '>=', 'version' => $lower],
            ['op' => '<', 'version' => $upper],
        ];
    }

    /** @return list<array{op: string, version: string}> */
    private static function tildeComparators(string $version, string $source): array
    {
        $parts = self::partialParts($version, $source);
        $major = self::partAt($parts, 0) ?? 0;
        $minor = self::partAt($parts, 1);
        $lower = self::fullVersion($major, $minor ?? 0, self::partAt($parts, 2) ?? 0);
        if ($minor !== null) {
            $upper = self::fullVersion($major, $minor + 1, 0);
        } else {
            $upper = self::fullVersion($major + 1, 0, 0);
        }

        return [
            ['op' => '>=', 'version' => $lower],
            ['op' => '<', 'version' => $upper],
        ];
    }

    /** @return list<array{op: string, version: string}> */
    private static function wildcardComparators(string $version, string $source): array
    {
        $lowerName = strtolower($version);
        if ($lowerName === '*' || $lowerName === 'x') {
            return [];
        }
        $segments = explode('.', $lowerName);
        if (count($segments) > 3) {
            throw new \InvalidArgumentException('版本约束格式非法：' . $version);
        }
        $hasWildcard = false;
        foreach ($segments as $segment) {
            if (in_array($segment, ['*', 'x'], true)) {
                $hasWildcard = true;
                continue;
            }
            if ($hasWildcard) {
                throw new \InvalidArgumentException('通配符位置非法：' . $version);
            }
        }
        if (in_array($segments[0], ['*', 'x'], true)) {
            return [];
        }
        $major = self::numberPart($segments[0], $source);
        if (!isset($segments[1]) || in_array($segments[1], ['*', 'x'], true)) {
            return [
                ['op' => '>=', 'version' => self::fullVersion($major, 0, 0)],
                ['op' => '<', 'version' => self::fullVersion($major + 1, 0, 0)],
            ];
        }
        $minor = self::numberPart($segments[1], $source);
        if (!isset($segments[2]) || in_array($segments[2], ['*', 'x'], true)) {
            return [
                ['op' => '>=', 'version' => self::fullVersion($major, $minor, 0)],
                ['op' => '<', 'version' => self::fullVersion($major, $minor + 1, 0)],
            ];
        }

        throw new \InvalidArgumentException('通配符位置非法：' . $version);
    }

    private static function isWildcard(string $version): bool
    {
        return str_contains($version, '*')
            || str_contains(strtolower($version), 'x')
            || preg_match('/^\d+(?:\.\d+)?$/', $version) === 1;
    }

    /**
     * 解析 ^/~ 后面的 1、1.2、1.2.3 三种形态。
     *
     * @return array{0?: int, 1?: int, 2?: int}
     */
    private static function partialParts(string $version, string $source): array
    {
        if (preg_match('/^\d+(?:\.\d+){0,2}$/', $version) !== 1) {
            throw new \InvalidArgumentException('版本约束缺少有效版本号：' . $source);
        }
        $parts = [];
        foreach (explode('.', $version) as $index => $segment) {
            $parts[$index] = self::numberPart($segment, $source);
        }

        return $parts;
    }

    /**
     * @param array<int, int> $parts
     */
    private static function partAt(array $parts, int $index): ?int
    {
        return $parts[$index] ?? null;
    }

    private static function numberPart(string $segment, string $source): int
    {
        if (preg_match('/^(0|[1-9]\d*)$/', $segment) !== 1) {
            throw new \InvalidArgumentException('版本号段非法：' . $source);
        }

        return (int) $segment;
    }

    private static function fullVersion(int $major, int $minor, int $patch): string
    {
        return $major . '.' . $minor . '.' . $patch;
    }

    private static function compare(string $version, string $op, string $target): bool
    {
        $result = KernelApiVersion::compare($version, $target);

        return match ($op) {
            '>' => $result > 0,
            '>=' => $result >= 0,
            '<' => $result < 0,
            '<=' => $result <= 0,
            default => false,
        };
    }
}
