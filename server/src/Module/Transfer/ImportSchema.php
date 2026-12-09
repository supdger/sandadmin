<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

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
                throw new \InvalidArgumentException(ErrorText::detail('import_field_duplicate_prefix') . $field->name);
            }
            $this->fields[$field->name] = $field;
        }
        if ($keyFields === []) {
            throw new \InvalidArgumentException(ErrorText::detail('import_idempotency_key_field_required'));
        }
        foreach ($keyFields as $name) {
            $field = $this->fields[$name] ?? null;
            if ($field === null || !$field->isRequired) {
                throw new \InvalidArgumentException(ErrorText::detail('import_idempotency_key_field_registered_required'));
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
                $issues[] = new ImportIssue($line, $name, 'UNKNOWN_FIELD', ErrorText::detail('field_not_registered_in_import_schema'));
            }
        }
        foreach ($this->fields as $name => $field) {
            $value = $row[$name] ?? null;
            if ($value === null || ($fromText && $value === '')) {
                if ($field->isRequired) {
                    $issues[] = new ImportIssue($line, $name, 'REQUIRED', ErrorText::detail('required_field_missing'));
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

    /** @return array{object: array<array-key, mixed>}|null */
    private function decodeJsonRow(?string $source, bool $fromText): ?array
    {
        if ($fromText || $source === null) {
            return null;
        }
        $decoded = (new JsonTypeParser())->parse($source);
        if (!is_array($decoded) || !isset($decoded['object']) || !is_array($decoded['object'])) {
            return null;
        }

        return ['object' => $decoded['object']];
    }

    /**
     * @param array<string, mixed> $raw
     * @param array{object: array<array-key, mixed>}|null $row
     * @return array{bool, mixed}
     */
    private function typedKeyJson(string $name, array $raw, bool $fromText, ?array $row): array
    {
        if ($fromText) {
            $text = $raw[$name] ?? null;
            if (!is_string($text)) {
                return [false, null];
            }

            return [true, (new JsonTypeParser())->parse($text)];
        }
        if ($row === null || !array_key_exists($name, $row['object'])) {
            return [false, null];
        }

        return [true, $row['object'][$name]];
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
