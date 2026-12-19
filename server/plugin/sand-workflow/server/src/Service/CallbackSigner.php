<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use SandWorkflow\Exception\ValidationException;

/** 审批终态回调 HMAC-SHA256 签名器；签名串为「时间戳 + 换行 + canonical JSON 正文」。 */
final class CallbackSigner
{
    public const SIGNATURE_HEADER = 'X-Sand-Workflow-Signature';
    public const TIMESTAMP_HEADER = 'X-Sand-Workflow-Timestamp';
    public const EVENT_KEY_HEADER = 'X-Sand-Workflow-Event-Key';
    public const KEY_ID_HEADER = 'X-Sand-Workflow-Key-Id';

    /**
     * @param array<string, mixed> $event
     * @return array{body: string, headers: array<string, string>}
     */
    public function sign(array $event, string $secret, string $keyId, ?int $timestamp = null): array
    {
        if ($secret === '') {
            throw new ValidationException('回调签名密钥不能为空');
        }
        $time = $timestamp ?? time();
        $body = self::canonicalJson($event);
        $signature = hash_hmac('sha256', (string) $time . "\n" . $body, $secret);

        return [
            'body' => $body,
            'headers' => [
                self::SIGNATURE_HEADER => 'sha256=' . $signature,
                self::TIMESTAMP_HEADER => (string) $time,
                self::EVENT_KEY_HEADER => (string) ($event['event_key'] ?? ''),
                self::KEY_ID_HEADER => $keyId,
            ],
        ];
    }

    /** @param array<string, string> $headers */
    public function verify(string $body, array $headers, string $secret, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        if ($secret === '' || $toleranceSeconds < 0) {
            return false;
        }
        $signature = self::headerValue($headers, self::SIGNATURE_HEADER);
        $timestampText = self::headerValue($headers, self::TIMESTAMP_HEADER);
        if (!is_string($signature) || !is_string($timestampText) || preg_match('/^[0-9]+$/', $timestampText) !== 1) {
            return false;
        }
        $timestamp = (int) $timestampText;
        $current = $now ?? time();
        if (abs($current - $timestamp) > $toleranceSeconds) {
            return false;
        }
        $expected = 'sha256=' . hash_hmac('sha256', $timestampText . "\n" . $body, $secret);

        return hash_equals($expected, $signature);
    }

    /** @param array<string, string> $headers */
    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $headerName => $value) {
            if (strcasecmp((string) $headerName, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $value */
    public static function canonicalJson(array $value): string
    {
        $json = json_encode(self::sortValue($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new ValidationException('回调事件无法编码为 JSON');
        }

        return $json;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function sortValue(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortValue($item);
            }
        }

        return $value;
    }
}
