<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** canonical JSON：对象键排序、UTF-8 不转义、斜杠不转义，保证同一事件跨进程哈希一致。 */
final class AuditCanonicalJson
{
    /** @param array<array-key, mixed> $payload */
    public static function encode(array $payload): string
    {
        $json = json_encode(self::normalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            throw new \InvalidArgumentException('审计负载不能编码为 canonical JSON');
        }

        return $json;
    }

    /** @param array<array-key, mixed> $payload */
    public static function assertEncodable(array $payload): void
    {
        self::normalize($payload);
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            self::assertString($value);

            return $value;
        }
        if ($value === null || is_int($value) || is_bool($value)) {
            return $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('审计负载不能包含非有限浮点数');
            }

            return $value;
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('审计负载只能包含 null、标量与数组');
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }
        $object = [];
        foreach ($value as $key => $item) {
            $key = (string) $key;
            self::assertString($key);
            $object[$key] = self::normalize($item);
        }
        ksort($object, SORT_STRING);

        return $object;
    }

    /** PostgreSQL jsonb 不能表示含 NUL 的文本；入队前必须拒绝而不是让落库随机失败。 */
    private static function assertString(string $value): void
    {
        if (str_contains($value, "\0")) {
            throw new \InvalidArgumentException('审计负载不能包含 NUL 字符');
        }
    }
}
