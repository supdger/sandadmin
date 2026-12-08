<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * AI 工具参数的 JSON Schema 子集校验器。只支持明确列出的关键字段；
 * 不支持引用、动态关键字、pattern 与 anyOf，避免把不可判定逻辑带进安全闸门。
 */
final readonly class AiSchemaValidator
{
    private const TYPES = ['object', 'array', 'string', 'integer', 'number', 'boolean'];
    private const COMMON_KEYS = ['type', 'description', 'title', 'enum'];
    private const OBJECT_KEYS = ['properties', 'required', 'additionalProperties'];
    private const ARRAY_KEYS = ['items', 'minItems', 'maxItems'];
    private const STRING_KEYS = ['minLength', 'maxLength'];
    private const NUMBER_KEYS = ['minimum', 'maximum'];

    /** @param array<string, mixed> $schema */
    public static function assertSchema(array $schema): void
    {
        self::assertNode($schema, true);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string> 确定性校验错误；空数组表示通过
     */
    public static function validate(array $schema, mixed $value): array
    {
        $errors = [];
        self::validateNode($schema, $value, '$', $errors);

        return $errors;
    }

    /** @param array<array-key, mixed> $schema */
    private static function assertNode(array $schema, bool $root): void
    {
        $type = $schema['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('AI 工具 Schema 缺少合法 type');
        }
        if ($root && $type !== 'object') {
            throw new \InvalidArgumentException('AI 工具根 Schema 必须是 object');
        }
        $allowed = array_merge(self::COMMON_KEYS, match ($type) {
            'object' => self::OBJECT_KEYS,
            'array' => self::ARRAY_KEYS,
            'string' => self::STRING_KEYS,
            'integer', 'number' => self::NUMBER_KEYS,
            default => [],
        });
        foreach (array_keys($schema) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new \InvalidArgumentException('AI 工具 Schema 含不支持的关键字段');
            }
        }
        if (isset($schema['enum'])) {
            if (!is_array($schema['enum']) || $schema['enum'] === [] || !array_is_list($schema['enum'])) {
                throw new \InvalidArgumentException('AI 工具 Schema enum 必须是非空列表');
            }
            foreach ($schema['enum'] as $item) {
                if (!is_string($item) && !is_int($item) && !is_float($item) && !is_bool($item) && $item !== null) {
                    throw new \InvalidArgumentException('AI 工具 Schema enum 只支持 JSON 标量');
                }
                if (is_float($item) && !is_finite($item)) {
                    throw new \InvalidArgumentException('AI 工具 Schema enum 数值必须有限');
                }
            }
        }
        foreach (['minLength', 'maxLength', 'minItems', 'maxItems'] as $key) {
            if (array_key_exists($key, $schema) && (!is_int($schema[$key]) || $schema[$key] < 0)) {
                throw new \InvalidArgumentException('AI 工具 Schema 长度与条数限制必须是非负整数');
            }
        }
        if (isset($schema['minLength'], $schema['maxLength']) && $schema['minLength'] > $schema['maxLength']) {
            throw new \InvalidArgumentException('AI 工具 Schema 字符串长度上下限颠倒');
        }
        if (isset($schema['minItems'], $schema['maxItems']) && $schema['minItems'] > $schema['maxItems']) {
            throw new \InvalidArgumentException('AI 工具 Schema 数组条数上下限颠倒');
        }
        foreach (['minimum', 'maximum'] as $key) {
            if (array_key_exists($key, $schema) && ((!is_int($schema[$key]) && !is_float($schema[$key])) || (is_float($schema[$key]) && !is_finite($schema[$key])))) {
                throw new \InvalidArgumentException('AI 工具 Schema 数值范围必须是有限数字');
            }
        }
        if (isset($schema['minimum'], $schema['maximum']) && $schema['minimum'] > $schema['maximum']) {
            throw new \InvalidArgumentException('AI 工具 Schema 数值上下限颠倒');
        }
        if (array_key_exists('additionalProperties', $schema) && !is_bool($schema['additionalProperties'])) {
            throw new \InvalidArgumentException('AI 工具 Schema additionalProperties 必须是布尔值');
        }
        if ($type === 'object') {
            $properties = $schema['properties'] ?? [];
            if (!is_array($properties)) {
                throw new \InvalidArgumentException('AI 工具 Schema properties 必须是对象');
            }
            foreach ($properties as $name => $child) {
                if (!is_string($name) || !is_array($child)) {
                    throw new \InvalidArgumentException('AI 工具 Schema 属性定义非法');
                }
                self::assertNode($child, false);
            }
            $required = $schema['required'] ?? [];
            if (!is_array($required)) {
                throw new \InvalidArgumentException('AI 工具 Schema required 必须是数组');
            }
            $seen = [];
            foreach ($required as $name) {
                if (!is_string($name) || !array_key_exists($name, $properties) || isset($seen[$name])) {
                    throw new \InvalidArgumentException('AI 工具 Schema required 引用未知或重复属性');
                }
                $seen[$name] = true;
            }
            if ($root && ($schema['additionalProperties'] ?? null) !== false) {
                throw new \InvalidArgumentException('AI 工具根 Schema 必须关闭额外属性');
            }
        }
        if ($type === 'array') {
            $items = $schema['items'] ?? null;
            if (!is_array($items)) {
                throw new \InvalidArgumentException('AI 工具数组 Schema 必须声明 items');
            }
            self::assertNode($items, false);
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param list<string> $errors
     */
    private static function validateNode(array $schema, mixed $value, string $path, array &$errors): void
    {
        $type = $schema['type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            $errors[] = $path . ' schema type is invalid';
            return;
        }
        if (!self::typeMatches($type, $value)) {
            $errors[] = $path . ' type must be ' . $type;
            return;
        }
        if (array_key_exists('enum', $schema) && is_array($schema['enum']) && !self::containsEnumValue($schema['enum'], $value)) {
            $errors[] = $path . ' must be one of enum';
            return;
        }
        match ($type) {
            'object' => self::validateObject($schema, is_array($value) ? $value : [], $path, $errors),
            'array' => self::validateArray($schema, is_array($value) ? $value : [], $path, $errors),
            'string' => self::validateString($schema, is_string($value) ? $value : '', $path, $errors),
            'integer', 'number' => self::validateNumber($schema, is_int($value) || is_float($value) ? $value : 0, $path, $errors),
            default => null,
        };
    }

    private static function typeMatches(string $type, mixed $value): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    /** @param array<array-key, mixed> $enum */
    private static function containsEnumValue(array $enum, mixed $value): bool
    {
        foreach ($enum as $item) {
            if ((is_int($item) || is_float($item)) && (is_int($value) || is_float($value))) {
                if (self::numericEquals($item, $value)) {
                    return true;
                }
                continue;
            }
            if ($item === $value) {
                return true;
            }
        }

        return false;
    }

    private static function numericEquals(int|float $left, int|float $right): bool
    {
        if (is_int($left) && is_int($right)) {
            return $left === $right;
        }
        if (is_float($left) && is_float($right)) {
            return $left === $right;
        }

        $integer = is_int($left) ? $left : $right;
        $float = is_float($left) ? $left : $right;
        if (!is_finite($float) || floor($float) !== $float) {
            return false;
        }
        if ($float < -9223372036854775808.0 || $float >= 9223372036854775808.0) {
            return false;
        }

        return (int) $float === $integer;
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param array<array-key, mixed> $value
     * @param list<string> $errors
     */
    private static function validateObject(array $schema, array $value, string $path, array &$errors): void
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        foreach ($required as $name) {
            if (is_string($name) && !array_key_exists($name, $value)) {
                $errors[] = $path . '.' . $name . ' is required';
            }
        }
        foreach ($value as $name => $item) {
            if (!is_string($name)) {
                $errors[] = $path . ' object key must be string';
                continue;
            }
            if (!array_key_exists($name, $properties)) {
                if (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = $path . '.' . $name . ' is not allowed';
                }
                continue;
            }
            $child = $properties[$name];
            if (is_array($child)) {
                self::validateNode($child, $item, $path . '.' . $name, $errors);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param array<array-key, mixed> $value
     * @param list<string> $errors
     */
    private static function validateArray(array $schema, array $value, string $path, array &$errors): void
    {
        $count = count($value);
        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            $errors[] = $path . ' has too few items';
        }
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            $errors[] = $path . ' has too many items';
        }
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : null;
        if ($items === null) {
            return;
        }
        foreach ($value as $index => $item) {
            self::validateNode($items, $item, $path . '[' . $index . ']', $errors);
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param list<string> $errors
     */
    private static function validateString(array $schema, string $value, string $path, array &$errors): void
    {
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            $errors[] = $path . ' is too short';
        }
        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            $errors[] = $path . ' is too long';
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     * @param list<string> $errors
     */
    private static function validateNumber(array $schema, int|float $value, string $path, array &$errors): void
    {
        if (isset($schema['minimum']) && (is_int($schema['minimum']) || is_float($schema['minimum'])) && $value < $schema['minimum']) {
            $errors[] = $path . ' is below minimum';
        }
        if (isset($schema['maximum']) && (is_int($schema['maximum']) || is_float($schema['maximum'])) && $value > $schema['maximum']) {
            $errors[] = $path . ' is above maximum';
        }
    }
}
