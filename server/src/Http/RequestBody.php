<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Webman\Http\Request;

/**
 * 请求体解析入口。Workerman 的 post() 会按原文缓存 JSON 到进程静态区，
 * 口令与找回令牌 body 不能走那条路径；这里每次只在本请求内存中解析。
 */
final class RequestBody
{
    /** @return array<string, mixed> */
    public static function parse(Request $request): array
    {
        $raw = $request->rawBody();
        if ($raw === '') {
            return [];
        }
        $header = $request->header('content-type', '');
        $contentType = strtolower(is_string($header) ? $header : '');
        if (str_contains($contentType, 'json')) {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? self::stringKeys($decoded) : [];
        }
        $decoded = [];
        parse_str($raw, $decoded);

        return self::stringKeys($decoded);
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    private static function stringKeys(array $raw): array
    {
        $result = [];
        foreach ($raw as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
