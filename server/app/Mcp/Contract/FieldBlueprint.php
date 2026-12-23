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
        public ?string $comment = null,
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
        $semantic = self::optionalString($data, 'semantic');
        $comment = self::optionalString($data, 'comment');

        return new self(
            self::requiredString($data, 'field_id'),
            self::requiredString($data, 'name'),
            self::requiredString($data, 'type'),
            $protection,
            self::optionalBool($data, 'required'),
            $semantic,
            $comment,
        );
    }

    /** @return array{field_id:string,name:string,type:string,protection:string,required:bool,semantic?:string,comment?:string} */
    public function toArray(): array
    {
        $data = [
            'field_id' => $this->fieldId,
            'name' => $this->name,
            'type' => $this->type,
            'protection' => $this->protection->value,
            'required' => $this->required,
        ];
        if ($this->semantic !== null) {
            $data['semantic'] = $this->semantic;
        }
        if ($this->comment !== null) {
            $data['comment'] = $this->comment;
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private static function optionalString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data)) {
            return null;
        }
        $value = $data[$key];
        if (!is_string($value)) {
            throw new InvalidArgumentException($key . ' 必须是字符串');
        }

        return $value;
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
