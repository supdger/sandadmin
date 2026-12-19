<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use SandWorkflow\Exception\ValidationException;

final class BranchPicker
{
    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $variables
     */
    public function choose(array $node, array $variables): string
    {
        foreach ((array) ($node['branches'] ?? []) as $branch) {
            if (!is_array($branch) || !is_array($branch['when'] ?? null) || !is_string($branch['next'] ?? null)) {
                continue;
            }
            if ($this->matches($branch['when'], $variables)) {
                return $branch['next'];
            }
        }
        $fallback = $node['else_next'] ?? null;
        if (!is_string($fallback)) {
            throw new ValidationException('条件分支没有可走后继');
        }

        return $fallback;
    }

    /**
     * @param array<string, mixed> $when
     * @param array<string, mixed> $variables
     */
    private function matches(array $when, array $variables): bool
    {
        $field = $when['field'] ?? '';
        if (!is_string($field) || !array_key_exists($field, $variables)) {
            return false;
        }
        $left = $variables[$field];
        $right = $when['value'] ?? null;
        $op = $when['op'] ?? '';

        return match ($op) {
            'eq' => $left === $right,
            'neq' => $left !== $right,
            'gt' => is_numeric($left) && is_numeric($right) && $left > $right,
            'gte' => is_numeric($left) && is_numeric($right) && $left >= $right,
            'lt' => is_numeric($left) && is_numeric($right) && $left < $right,
            'lte' => is_numeric($left) && is_numeric($right) && $left <= $right,
            'in' => is_array($right) && in_array($left, $right, true),
            'contains' => $this->contains($left, $right),
            default => false,
        };
    }

    private function contains(mixed $left, mixed $right): bool
    {
        if (is_string($left) && (is_string($right) || is_numeric($right))) {
            return str_contains($left, (string) $right);
        }
        if (is_array($left)) {
            return in_array($right, $left, true);
        }

        return false;
    }
}
