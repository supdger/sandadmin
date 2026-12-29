<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 已删除字段墓碑：稳定 ID、原字段名和删除版本缺一不可。 */
final readonly class FieldTombstone
{
    public function __construct(
        public string $fieldId,
        public string $originalName,
        public string $deletedInVersion,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            self::requiredString($data, 'field_id'),
            self::requiredString($data, 'name'),
            self::requiredString($data, 'deleted_in'),
        );
    }

    /** @return array{field_id:string,name:string,deleted_in:string} */
    public function toArray(): array
    {
        return [
            'field_id' => $this->fieldId,
            'name' => $this->originalName,
            'deleted_in' => $this->deletedInVersion,
        ];
    }

    /** @param array<string, mixed> $data */
    private static function requiredString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException('tombstones.' . $key . ' 必须是非空字符串');
        }

        return $value;
    }
}
