<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandWorkflow\Service;

use SandWorkflow\Contract\TerminalEventSender;
use SandWorkflow\Exception\ConflictException;

/** 用 HTTPS POST 投递终态事件；证书链与主机名强制校验，不允许关闭。 */
final class HttpEventSender implements TerminalEventSender
{
    public function __construct(private readonly string $endpointUrl, private readonly int $timeoutSeconds = 5)
    {
        $parts = parse_url($endpointUrl);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $localTest = $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true);
        if ($scheme !== 'https' && !$localTest) {
            throw new \InvalidArgumentException('终态回调地址必须使用 HTTPS');
        }
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, string> $headers
     */
    public function send(array $event, array $headers, string $body): void
    {
        $lines = ['Content-Type: application/json; charset=utf-8'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $curl = curl_init($this->endpointUrl);
        if ($curl === false) {
            throw new ConflictException('终态事件投递器初始化失败');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(1, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $result = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($result) || $status < 200 || $status >= 300) {
            throw new ConflictException('终态事件投递失败：' . ($error !== '' ? $error : 'HTTP ' . $status));
        }
    }
}
