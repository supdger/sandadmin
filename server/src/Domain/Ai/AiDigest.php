<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** JSON 规范化与摘要：对象键递归排序，保证同一语义参数得到同一摘要。 */
final readonly class AiDigest
{
    /** @param array<string, mixed> $arguments */
    public static function ofArguments(array $arguments): string
    {
        return hash('sha256', self::canonical($arguments));
    }

    public static function canonical(mixed $value): string
    {
        $json = json_encode(self::normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \InvalidArgumentException('AI 参数无法规范化 JSON');
        }

        return $json;
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('AI 参数只支持 JSON 标量与数组');
        }
        if (array_is_list($value)) {
            $list = [];
            foreach ($value as $item) {
                $list[] = self::normalize($item);
            }

            return $list;
        }
        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('AI 参数对象键必须是字符串');
            }
            $object[$key] = self::normalize($item);
        }
        ksort($object, SORT_STRING);

        return $object;
    }
}
