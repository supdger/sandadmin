<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/** PHP 关联数组无法区分空 JSON object 与空 JSON array，用该标记保留空 object。 */
final class JsonEmptyObject
{
}

/**
 * catalog.schema.json 使用的 JSON Schema 子集校验器。
 * 覆盖本仓 schema 使用的 type/const/enum/required/properties/additionalProperties/
 * items/pattern/format/minimum/minLength/maxLength/minItems/maxItems/uniqueItems/
 * minProperties/propertyNames，不追求实现完整 JSON Schema 规范。
 */
final class JsonSchemaValidator
{
    /** @return list<string> */
    public function validate(mixed $data, array $schema, string $path = '$'): array
    {
        $errors = [];

        if (isset($schema['type'])) {
            if (!$this->typeMatches($data, $schema['type'])) {
                $errors[] = $path . ' 类型不符合 schema';
                return $errors;
            }
        }

        if (array_key_exists('const', $schema) && $data !== $schema['const']) {
            $errors[] = $path . ' 必须等于常量 ' . json_encode($schema['const'], JSON_UNESCAPED_UNICODE);
        }

        if (isset($schema['enum']) && !in_array($data, $schema['enum'], true)) {
            $errors[] = $path . ' 不在允许枚举内';
        }

        if (is_string($data)) {
            if (isset($schema['pattern']) && !$this->patternMatches($schema['pattern'], $data)) {
                $errors[] = $path . ' 字符串格式不符合 pattern';
            }
            $length = $this->stringLength($data);
            if (isset($schema['minLength']) && $length < $schema['minLength']) {
                $errors[] = $path . ' 字符串长度不足 ' . $schema['minLength'];
            }
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
                $errors[] = $path . ' 字符串长度超过 ' . $schema['maxLength'];
            }
            if (($schema['format'] ?? null) === 'date-time' && !$this->isDateTime($data)) {
                $errors[] = $path . ' 不是 RFC3339 date-time';
            }
        }

        if (is_int($data) || is_float($data)) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = $path . ' 小于 minimum ' . $schema['minimum'];
            }
        }

        if (is_array($data) && $this->isList($data)) {
            if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
                $errors[] = $path . ' 数组元素少于 minItems';
            }
            if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
                $errors[] = $path . ' 数组元素多于 maxItems';
            }
            if (($schema['uniqueItems'] ?? false) === true) {
                $seen = [];
                foreach ($data as $item) {
                    $key = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if (isset($seen[$key])) {
                        $errors[] = $path . ' 数组元素重复';
                        break;
                    }
                    $seen[$key] = true;
                }
            }
            if (isset($schema['items']) && is_array($schema['items'])) {
                foreach ($data as $index => $item) {
                    array_push($errors, ...$this->validate($item, $schema['items'], $path . '[' . $index . ']'));
                }
            }
        }

        if ($data instanceof JsonEmptyObject || (is_array($data) && !$this->isList($data))) {
            $objectProperties = $data instanceof JsonEmptyObject ? [] : $data;
            if (isset($schema['minProperties']) && count($objectProperties) < $schema['minProperties']) {
                $errors[] = $path . ' 对象属性少于 minProperties';
            }
            foreach (($schema['required'] ?? []) as $requiredKey) {
                if (!array_key_exists($requiredKey, $objectProperties)) {
                    $errors[] = $path . '.' . $requiredKey . ' 缺少必填字段';
                }
            }

            $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            foreach ($properties as $key => $childSchema) {
                if (array_key_exists($key, $objectProperties)) {
                    array_push($errors, ...$this->validate($objectProperties[$key], $childSchema, $path . '.' . $key));
                }
            }

            if (isset($schema['propertyNames'])) {
                foreach (array_keys($objectProperties) as $key) {
                    array_push($errors, ...$this->validatePropertyName((string) $key, $schema['propertyNames'], $path));
                }
            }

            $additional = $schema['additionalProperties'] ?? true;
            foreach ($objectProperties as $key => $value) {
                if (array_key_exists($key, $properties)) {
                    continue;
                }
                if ($additional === false) {
                    $errors[] = $path . '.' . $key . ' 存在未声明字段';
                    continue;
                }
                if (is_array($additional)) {
                    array_push($errors, ...$this->validate($value, $additional, $path . '.' . $key));
                }
            }
        }

        return array_values(array_unique($errors));
    }

    private function typeMatches(mixed $data, mixed $type): bool
    {
        foreach ((array) $type as $one) {
            $matched = match ($one) {
                'object' => $data instanceof JsonEmptyObject || (is_array($data) && !$this->isList($data)),
                'array' => is_array($data) && $this->isList($data),
                'string' => is_string($data),
                'integer' => is_int($data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => false,
            };
            if ($matched) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $rule */
    private function validatePropertyName(string $key, array $rule, string $path): array
    {
        $errors = [];
        if (isset($rule['enum']) && !in_array($key, $rule['enum'], true)) {
            $errors[] = $path . ' 属性名 ' . $key . ' 不在允许枚举内';
        }
        if (isset($rule['pattern']) && !$this->patternMatches($rule['pattern'], $key)) {
            $errors[] = $path . ' 属性名 ' . $key . ' 不符合 pattern';
        }

        return $errors;
    }

    private function patternMatches(string $pattern, string $value): bool
    {
        $delimiter = '~';
        $regex = $delimiter . str_replace($delimiter, '\\' . $delimiter, $pattern) . $delimiter . 'u';
        $result = @preg_match($regex, $value);

        return $result === 1;
    }

    private function isDateTime(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return false;
        }
        $normalized = str_replace('Z', '+00:00', $value);
        $date = date_create_immutable($normalized);

        return $date !== false;
    }

    private function stringLength(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    /** @param array<mixed> $value */
    private function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1) || $value === [];
    }
}
