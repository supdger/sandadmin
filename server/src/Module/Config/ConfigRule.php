<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Config;

use Sandadmin\Application\Error\ErrorText;

/**
 * @phpstan-type ConfigValue string|int|float|bool|array<array-key, mixed>|null
 */
final class ConfigRule
{
    private const KEY_PATTERN = '/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*\z/';

    /**
     * @param ConfigValue $fallback
     */
    public function __construct(
        public readonly string $key,
        public readonly ConfigType $type,
        public readonly bool $isRequired = true,
        public readonly mixed $fallback = null,
        public readonly bool $canOverride = true,
        public readonly bool $isHot = true,
        public readonly ?float $minimum = null,
        public readonly ?float $maximum = null,
        public readonly ?int $maxLength = null,
        public readonly ?string $pattern = null,
    ) {
        if (strlen($key) > 128 || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ConfigException::invalidKey($key);
        }
        if ($this->type === ConfigType::Secret && $fallback !== null) {
            throw ConfigException::invalidValue($key, ErrorText::detail('sensitive_config_plain_default_forbidden'));
        }
        if ($this->type === ConfigType::Secret && $this->isHot) {
            throw ConfigException::invalidValue($key, ErrorText::detail('sensitive_config_hot_cache_forbidden'));
        }
        if ($this->minimum !== null && $this->maximum !== null && $this->minimum > $this->maximum) {
            throw new \InvalidArgumentException(ErrorText::detail('config_minimum_greater_than_maximum'));
        }
        if ($this->maxLength !== null && $this->maxLength < 1) {
            throw new \InvalidArgumentException(ErrorText::detail('config_length_limit_positive_integer_required'));
        }
        if ($fallback !== null) {
            $this->validate($fallback);
        }
    }

    /**
     * @param ConfigValue $value
     *
     * @return ConfigValue
     */
    public function validate(mixed $value): mixed
    {
        if ($value === null) {
            if ($this->isRequired) {
                throw ConfigException::missingValue($this->key);
            }

            return null;
        }

        $checked = match ($this->type) {
            ConfigType::Boolean => $this->validateBool($value),
            ConfigType::Integer => $this->validateInt($value),
            ConfigType::Float => $this->validateFloat($value),
            ConfigType::Text => $this->validateText($value, false),
            ConfigType::Json => $this->validateJson($value),
            ConfigType::Secret => $this->validateText($value, true),
        };
        $this->validateRange($checked);

        return $checked;
    }

    /**
     * @param ConfigValue $value
     */
    public function encode(mixed $value): string
    {
        $checked = $this->validate($value);
        if ($checked === null) {
            return '';
        }
        if ($this->type === ConfigType::Boolean) {
            return $checked ? 'true' : 'false';
        }
        if ($this->type === ConfigType::Json) {
            return json_encode($checked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (is_string($checked) || is_int($checked) || is_float($checked)) {
            return (string) $checked;
        }

        throw ConfigException::invalidValue($this->key, ErrorText::detail('config_value_type_not_encodable'));
    }

    /**
     * @return ConfigValue
     */
    public function decode(string $stored): mixed
    {
        try {
            $decoded = match ($this->type) {
                ConfigType::Boolean => $this->decodeBool($stored),
                ConfigType::Integer => $this->decodeInt($stored),
                ConfigType::Float => $this->decodeFloat($stored),
                ConfigType::Text, ConfigType::Secret => $stored,
                ConfigType::Json => $this->decodeJson($stored),
            };
        } catch (\JsonException) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('json_parse_failed'));
        }

        return $this->validate($decoded);
    }

    /** @return array<array-key, mixed> */
    private function decodeJson(string $stored): array
    {
        $decoded = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('json_array_or_object_required'));
        }

        return $decoded;
    }

    private function decodeBool(string $stored): bool
    {
        return match ($stored) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw ConfigException::invalidValue($this->key, ErrorText::detail('boolean_true_false_only')),
        };
    }

    private function decodeInt(string $stored): int
    {
        if (preg_match('/\A-?\d+\z/', $stored) !== 1) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('integer_format_invalid'));
        }
        $number = filter_var($stored, FILTER_VALIDATE_INT);
        if (!is_int($number)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('integer_platform_range_exceeded'));
        }

        return $number;
    }

    private function decodeFloat(string $stored): float
    {
        if (!is_numeric($stored)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('float_format_invalid'));
        }
        $number = (float) $stored;
        if (!is_finite($number)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('finite_float_required'));
        }

        return $number;
    }

    /** @param ConfigValue $value */
    private function validateBool(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('boolean_required'));
        }

        return $value;
    }

    /** @param ConfigValue $value */
    private function validateInt(mixed $value): int
    {
        if (!is_int($value)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('integer_invalid'));
        }

        return $value;
    }

    /** @param ConfigValue $value */
    private function validateFloat(mixed $value): float
    {
        if (!is_int($value) && !is_float($value)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('float_required'));
        }
        $number = (float) $value;
        if (!is_finite($number)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('finite_float_required'));
        }

        return $number;
    }

    /** @param ConfigValue $value */
    private function validateText(mixed $value, bool $secret): string
    {
        if (!is_string($value)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('string_invalid'));
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('valid_utf8_required'));
        }
        if ($secret && $value === '') {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('sensitive_value_required'));
        }
        if ($this->maxLength !== null && mb_strlen($value, 'UTF-8') > $this->maxLength) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('length_limit_exceeded'));
        }
        if ($this->pattern !== null && preg_match($this->pattern, $value) !== 1) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('format_constraint_mismatch'));
        }

        return $value;
    }

    /**
     * @param ConfigValue $value
     *
     * @return array<array-key, mixed>
     */
    private function validateJson(mixed $value): array
    {
        if (!is_array($value)) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('json_array_or_object_required'));
        }
        json_encode($value, JSON_THROW_ON_ERROR);

        return $value;
    }

    /** @param ConfigValue $value */
    private function validateRange(mixed $value): void
    {
        if (!is_int($value) && !is_float($value)) {
            return;
        }
        $number = (float) $value;
        if ($this->minimum !== null && $number < $this->minimum) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('below_minimum'));
        }
        if ($this->maximum !== null && $number > $this->maximum) {
            throw ConfigException::invalidValue($this->key, ErrorText::detail('above_maximum'));
        }
    }
}
