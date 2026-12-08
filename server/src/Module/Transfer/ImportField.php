<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/**
 * @phpstan-type ImportValue string|int|float|bool|array<array-key, mixed>|null
 */
final class ImportField
{
    public function __construct(
        public readonly string $name,
        public readonly ImportFieldType $type,
        public readonly bool $isRequired = true,
        public readonly ?float $minimum = null,
        public readonly ?float $maximum = null,
        public readonly ?int $maxLength = null,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1) {
            throw TransferException::badValue($name, '字段名必须是小写蛇形');
        }
        if ($this->minimum !== null && $this->maximum !== null && $this->minimum > $this->maximum) {
            throw new \InvalidArgumentException('导入字段下限不能大于上限');
        }
        if ($this->maxLength !== null && $this->maxLength < 1) {
            throw new \InvalidArgumentException('导入字段长度上限必须为正整数');
        }
    }

    /**
     * 原始输入类型未知，所以在边界接收 mixed 并在这里完成强类型收窄。
     *
     * @return string|int|float|bool|array<array-key, mixed>
     */
    public function check(mixed $value, bool $fromText): mixed
    {
        $checked = match ($this->type) {
            ImportFieldType::Boolean => $this->checkBool($value, $fromText),
            ImportFieldType::Integer => $this->checkInt($value, $fromText),
            ImportFieldType::Float => $this->checkFloat($value, $fromText),
            ImportFieldType::Text => $this->checkText($value),
            ImportFieldType::Json => $this->checkJson($value, $fromText),
        };
        if (is_int($checked) || is_float($checked)) {
            $number = (float) $checked;
            if ($this->minimum !== null && $number < $this->minimum) {
                throw TransferException::badValue($this->name, '低于允许下限');
            }
            if ($this->maximum !== null && $number > $this->maximum) {
                throw TransferException::badValue($this->name, '高于允许上限');
            }
        }

        return $checked;
    }

    private function checkBool(mixed $value, bool $fromText): bool
    {
        if (!$fromText && is_bool($value)) {
            return $value;
        }
        if ($fromText && is_string($value)) {
            return match ($value) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw TransferException::badValue($this->name, '必须是布尔值'),
            };
        }

        throw TransferException::badValue($this->name, '必须是布尔值');
    }

    private function checkInt(mixed $value, bool $fromText): int
    {
        if (!$fromText && is_int($value)) {
            return $value;
        }
        if ($fromText && is_string($value) && preg_match('/\A-?\d+\z/', $value) === 1) {
            $number = filter_var($value, FILTER_VALIDATE_INT);
            if (is_int($number)) {
                return $number;
            }
        }

        throw TransferException::badValue($this->name, '必须是整数');
    }

    private function checkFloat(mixed $value, bool $fromText): float
    {
        if (!$fromText && (is_int($value) || is_float($value))) {
            $number = (float) $value;
        } elseif ($fromText && is_string($value) && is_numeric($value)) {
            $number = (float) $value;
        } else {
            throw TransferException::badValue($this->name, '必须是浮点数');
        }
        if (!is_finite($number)) {
            throw TransferException::badValue($this->name, '浮点数必须有限');
        }

        return $number;
    }

    private function checkText(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw TransferException::badValue($this->name, '必须是合法 UTF-8 字符串');
        }
        if ($this->maxLength !== null && mb_strlen($value, 'UTF-8') > $this->maxLength) {
            throw TransferException::badValue($this->name, '长度超过上限');
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function checkJson(mixed $value, bool $fromText): array
    {
        if (!$fromText && is_array($value)) {
            return $value;
        }
        if ($fromText && is_string($value)) {
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw TransferException::badValue($this->name, 'JSON 无法解析');
            }
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw TransferException::badValue($this->name, '必须是 JSON 数组或对象');
    }
}
