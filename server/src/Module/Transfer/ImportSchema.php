<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/**
 * @phpstan-import-type ImportValue from ImportField
 */
final class ImportSchema
{
    /** @var array<string, ImportField> */
    private array $fields = [];

    /** @var list<string> */
    private array $keyFields;

    /**
     * @param list<ImportField> $fields
     * @param list<string> $keyFields
     */
    public function __construct(array $fields, array $keyFields)
    {
        foreach ($fields as $field) {
            if (isset($this->fields[$field->name])) {
                throw new \InvalidArgumentException('导入字段重复：' . $field->name);
            }
            $this->fields[$field->name] = $field;
        }
        if ($keyFields === []) {
            throw new \InvalidArgumentException('导入幂等键字段不能为空');
        }
        foreach ($keyFields as $name) {
            $field = $this->fields[$name] ?? null;
            if ($field === null || !$field->isRequired) {
                throw new \InvalidArgumentException('导入幂等键字段必须已登记且必填');
            }
        }
        $this->keyFields = $keyFields;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{values: array<string, ImportValue>, issues: list<ImportIssue>}
     */
    public function validate(array $row, bool $fromText, int $line): array
    {
        $values = [];
        $issues = [];
        foreach (array_keys($row) as $name) {
            if (!isset($this->fields[$name])) {
                $issues[] = new ImportIssue($line, $name, 'UNKNOWN_FIELD', '字段未在导入 schema 登记');
            }
        }
        foreach ($this->fields as $name => $field) {
            $value = $row[$name] ?? null;
            if ($value === null || ($fromText && $value === '')) {
                if ($field->isRequired) {
                    $issues[] = new ImportIssue($line, $name, 'REQUIRED', '必填字段缺失');
                } else {
                    $values[$name] = null;
                }
                continue;
            }
            try {
                $values[$name] = $field->check($value, $fromText);
            } catch (TransferException $error) {
                $issues[] = new ImportIssue($line, $name, 'INVALID_VALUE', $error->getMessage());
            }
        }

        return ['values' => $values, 'issues' => $issues];
    }

    /**
     * @param array<string, ImportValue> $values
     * @param array<string, mixed> $raw
     */
    public function dedupeKey(array $values, array $raw = [], bool $fromText = false, ?string $source = null): string
    {
        $typedRow = $this->decodeJsonRow($source, $fromText);
        $parts = [];
        foreach ($this->keyFields as $name) {
            $part = $this->normalize($values[$name] ?? null);
            if ($this->fields[$name]->type === ImportFieldType::Json) {
                [$found, $typed] = $this->typedKeyJson($name, $raw, $fromText, $typedRow);
                if ($found) {
                    $part = $typed;
                }
            }
            $parts[$name] = $part;
        }

        return hash('sha256', json_encode($parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function decodeJsonRow(?string $source, bool $fromText): ?\stdClass
    {
        if ($fromText || $source === null) {
            return null;
        }
        try {
            $decoded = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $decoded instanceof \stdClass ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{bool, mixed}
     */
    private function typedKeyJson(string $name, array $raw, bool $fromText, ?\stdClass $row): array
    {
        if ($fromText) {
            $text = $raw[$name] ?? null;
            if (!is_string($text)) {
                return [false, null];
            }
            try {
                $decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [false, null];
            }

            return [true, $this->typedJson($decoded)];
        }
        if ($row === null) {
            return [false, null];
        }
        $values = get_object_vars($row);
        if (!array_key_exists($name, $values)) {
            return [false, null];
        }

        return [true, $this->typedJson($values[$name])];
    }

    private function typedJson(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);
            $normalized = [];
            foreach ($properties as $key => $item) {
                $normalized[$key] = $this->typedJson($item);
            }

            return ['object' => $normalized];
        }
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $item) {
                $normalized[] = $this->typedJson($item);
            }

            return ['list' => $normalized];
        }

        return $value;
    }

    private function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $normalized = [];
            foreach ($value as $item) {
                $normalized[] = $this->normalize($item);
            }

            return $normalized;
        }
        ksort($value);
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = $this->normalize($item);
        }

        return $normalized;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->fields);
    }
}
