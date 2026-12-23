<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 单个字段的稳定契约。 */
final readonly class FieldBlueprint
{
    public function __construct(
        public string $fieldId,
        public string $name,
        public string $type,
        public FieldProtection $protection,
        public bool $required = false,
        public ?string $semantic = null,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $protectionValue = array_key_exists('protection', $data) ? $data['protection'] : FieldProtection::default()->value;
        if (!is_string($protectionValue)) {
            throw new InvalidArgumentException('protection 必须是字符串');
        }
        $protection = FieldProtection::tryFrom($protectionValue);
        if (!$protection instanceof FieldProtection) {
            throw new InvalidArgumentException('protection 不是合法保护级别');
        }
        $semantic = null;
        if (array_key_exists('semantic', $data)) {
            $semanticValue = $data['semantic'];
            if (!is_string($semanticValue)) {
                throw new InvalidArgumentException('semantic 必须是字符串');
            }
            $semantic = $semanticValue;
        }

        return new self(
            self::requiredString($data, 'field_id'),
            self::requiredString($data, 'name'),
            self::requiredString($data, 'type'),
            $protection,
            self::optionalBool($data, 'required'),
            $semantic,
        );
    }

    /** @param array<string, mixed> $data */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException($key . ' 必须是非空字符串');
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private static function optionalBool(array $data, string $key): bool
    {
        $value = array_key_exists($key, $data) ? $data[$key] : false;
        if (!is_bool($value)) {
            throw new InvalidArgumentException($key . ' 必须是布尔值');
        }

        return $value;
    }
}
