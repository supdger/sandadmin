<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use InvalidArgumentException;

/** 对外生产 MCP 固定统计形状契约。 */
final readonly class FixedMetricBlueprint
{
    /** float 无法精确表示 PHP_INT_MAX；2^63 是唯一安全的右开边界。 */
    private const INT64_EXCLUSIVE_FLOAT_BOUND = 9223372036854775808.0;
    /** @param list<string> $complementarySuppressionFields */
    public function __construct(
        public string $metricId,
        public string $name,
        public string $subject,
        public string $protectionSubject,
        public int $contributionLimit,
        public array $complementarySuppressionFields,
        public bool $sensitive,
        public bool $freeSliceEnabled,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $suppression = array_key_exists('complementary_suppression_fields', $data) ? $data['complementary_suppression_fields'] : [];
        if (!is_array($suppression)) {
            throw new InvalidArgumentException('complementary_suppression_fields 必须是字符串数组');
        }
        $suppressionFields = [];
        foreach ($suppression as $field) {
            if (!is_string($field) || $field === '') {
                throw new InvalidArgumentException('complementary_suppression_fields 必须是字符串数组');
            }
            $suppressionFields[] = $field;
        }

        return new self(
            self::requiredString($data, 'metric_id'),
            self::requiredString($data, 'name'),
            self::requiredString($data, 'subject'),
            self::requiredString($data, 'protection_subject'),
            self::positiveInt($data, 'contribution_limit'),
            $suppressionFields,
            self::requiredBool($data, 'sensitive'),
            self::optionalBool($data, 'free_slice_enabled'),
        );
    }

    /**
     * @return array{
     *     metric_id:string,
     *     name:string,
     *     subject:string,
     *     protection_subject:string,
     *     contribution_limit:int,
     *     complementary_suppression_fields:list<string>,
     *     sensitive:bool,
     *     free_slice_enabled:bool
     * }
     */
    public function toArray(): array
    {
        return [
            'metric_id' => $this->metricId,
            'name' => $this->name,
            'subject' => $this->subject,
            'protection_subject' => $this->protectionSubject,
            'contribution_limit' => $this->contributionLimit,
            'complementary_suppression_fields' => $this->complementarySuppressionFields,
            'sensitive' => $this->sensitive,
            'free_slice_enabled' => $this->freeSliceEnabled,
        ];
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
    private static function positiveInt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (
            is_float($value)
            && is_finite($value)
            && $value >= 1.0
            && $value < self::INT64_EXCLUSIVE_FLOAT_BOUND
            && floor($value) === $value
        ) {
            $integer = (int) $value;
            if ($integer >= 1) {
                return $integer;
            }
        }

        throw new InvalidArgumentException($key . ' 必须是正整数');
    }

    /** @param array<string, mixed> $data */
    private static function requiredBool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (!is_bool($value)) {
            throw new InvalidArgumentException($key . ' 必须是布尔值');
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
