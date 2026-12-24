<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace SandadminPerf;

/** 压测专用最小 HTTP 客户端：只依赖 ext-curl，保留状态码、耗时、响应头与传输错误。 */
final class HttpClient
{
    /**
     * @param array<string, string> $headers
     * @return array{status:int,latency_ms:float,body:string,headers:array<string,string>,error:string}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, float $timeoutSeconds = 5.0): array
    {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        if ($handle === false) {
            return ['status' => 0, 'latency_ms' => 0.0, 'body' => '', 'headers' => [], 'error' => 'curl_init_failed'];
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_CONNECTTIMEOUT_MS => (int) max(100, $timeoutSeconds * 500),
            CURLOPT_TIMEOUT_MS => (int) max(200, $timeoutSeconds * 1000),
            CURLOPT_ENCODING => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $started = microtime(true);
        $raw = curl_exec($handle);
        $latency = (microtime(true) - $started) * 1000;
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        curl_close($handle);

        if (!is_string($raw)) {
            return ['status' => $status, 'latency_ms' => $latency, 'body' => '', 'headers' => [], 'error' => $error !== '' ? $error : 'curl_exec_failed'];
        }
        $rawHeaders = substr($raw, 0, $headerSize);
        $responseBody = substr($raw, $headerSize);
        $parsedHeaders = [];
        foreach (explode("\r\n", $rawHeaders) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $value = trim(substr($line, $pos + 1));
            if ($name !== '') {
                if (isset($parsedHeaders[$name])) {
                    $parsedHeaders[$name] .= ', ' . $value;
                } else {
                    $parsedHeaders[$name] = $value;
                }
            }
        }

        return ['status' => $status, 'latency_ms' => $latency, 'body' => $responseBody, 'headers' => $parsedHeaders, 'error' => $error];
    }

    /** @param array{status:int,body:string,error:string} $response */
    public static function envelopeOk(array $response, int $expectedStatus = 200): bool
    {
        if ($response['status'] !== $expectedStatus || $response['error'] !== '') {
            return false;
        }
        $decoded = json_decode($response['body'], true);

        return is_array($decoded) && ($decoded['code'] ?? null) === 'OK';
    }

    /** @param array{status:int,body:string,error:string} $response */
    public static function healthOk(array $response, int $expectedStatus = 200, string $expectedState = 'ok'): bool
    {
        if ($response['status'] !== $expectedStatus || $response['error'] !== '') {
            return false;
        }
        $decoded = json_decode($response['body'], true);
        $expectedStates = $expectedState === 'ok' ? ['ok', 'ready'] : [$expectedState];

        return is_array($decoded) && in_array($decoded['status'] ?? null, $expectedStates, true);
    }

    /** @param array{headers:array<string,string>} $response */
    public static function sessionCookie(array $response): ?string
    {
        $cookie = $response['headers']['set-cookie'] ?? '';
        if (preg_match('/(?:^|,\s*)sandadmin_session=([0-9a-f]{64})/i', $cookie, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     * @return array{status:int,latency_ms:float,body:string,headers:array<string,string>,error:string}
     */
    public static function jsonRequest(string $method, string $url, array $data, array $headers = [], float $timeoutSeconds = 5.0): array
    {
        $headers['Content-Type'] = 'application/json';

        return self::request($method, $url, $headers, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $timeoutSeconds);
    }

    /** @param array{status:int,latency_ms:float,error:string} $response @return array<string,mixed> */
    public static function sample(string $operation, array $response, bool $ok): array
    {
        return [
            'operation' => $operation,
            'ok' => $ok,
            'status' => $response['status'],
            'latency_ms' => $response['latency_ms'],
            'error' => $response['error'],
        ];
    }
}
