<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Webman\Http\Request;

/** 请求体的请求局部解析：表单优先，空表单再按 JSON 对象解码，键收敛为字符串。 */
final class RequestPayload
{
    private function __construct()
    {
    }

    /** @return array<string, mixed> */
    public static function values(Request $request): array
    {
        $posted = $request->post();
        if (is_array($posted)) {
            $values = self::stringKeys($posted);
            if ($values !== []) {
                return $values;
            }
        }
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? self::stringKeys($decoded) : [];
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, mixed>
     */
    private static function stringKeys(array $raw): array
    {
        $values = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }
}
