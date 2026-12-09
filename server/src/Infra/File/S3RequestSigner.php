<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

/**
 * AWS Signature Version 4 签名器（service=s3）。
 * 覆盖头签名与预签名 URL；密钥只参与 HMAC，不进入返回值。
 */
final readonly class S3RequestSigner
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private string $accessKey,
        private string $secretKey,
        private string $region,
        private ?string $sessionToken = null,
    ) {
        if ($this->accessKey === '' || $this->secretKey === '' || $this->region === '') {
            throw new \InvalidArgumentException('S3 签名配置无效');
        }
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers 至少含 host；方法会补 x-amz-date 与 payload 哈希
     * @return array<string, string>
     */
    public function signedHeaders(
        string $method,
        string $canonicalPath,
        array $query,
        array $headers,
        string $payloadHash,
        \DateTimeImmutable $signedAt,
    ): array {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        $lower['x-amz-date'] = $signedAt->format('Ymd\THis\Z');
        $lower['x-amz-content-sha256'] = $payloadHash;
        if ($this->sessionToken !== null) {
            $lower['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($lower);
        $signedNames = implode(';', array_keys($lower));
        $canonicalHeaders = '';
        foreach ($lower as $name => $value) {
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $canonicalRequest = strtoupper($method) . "\n"
            . $canonicalPath . "\n"
            . self::canonicalQuery($query) . "\n"
            . $canonicalHeaders . "\n"
            . $signedNames . "\n"
            . $payloadHash;
        $scope = $this->scope($signedAt);
        $signature = $this->signature($canonicalRequest, $scope, $signedAt);
        $lower['authorization'] = self::ALGORITHM
            . ' Credential=' . $this->accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedNames
            . ', Signature=' . $signature;

        return $lower;
    }

    /** 生成 SigV4 预签名 GET URL；expiresSeconds 按 S3 上限不得超过 7 天。 */
    public function presignedGetUrl(
        string $baseUrl,
        string $canonicalPath,
        string $host,
        int $expiresSeconds,
        \DateTimeImmutable $signedAt,
    ): string {
        if ($expiresSeconds < 1 || $expiresSeconds > 604800) {
            throw new \InvalidArgumentException('S3 预签名有效期必须在 1 秒到 7 天之间');
        }
        $scope = $this->scope($signedAt);
        $query = [
            'X-Amz-Algorithm' => self::ALGORITHM,
            'X-Amz-Credential' => $this->accessKey . '/' . $scope,
            'X-Amz-Date' => $signedAt->format('Ymd\THis\Z'),
            'X-Amz-Expires' => (string) $expiresSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ];
        if ($this->sessionToken !== null) {
            $query['X-Amz-Security-Token'] = $this->sessionToken;
        }
        $canonicalQuery = self::canonicalQuery($query);
        $canonicalRequest = "GET\n"
            . $canonicalPath . "\n"
            . $canonicalQuery . "\n"
            . 'host:' . $host . "\n\n"
            . "host\n"
            . 'UNSIGNED-PAYLOAD';
        $signature = $this->signature($canonicalRequest, $scope, $signedAt);

        return $baseUrl . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /** @param array<string, string> $query */
    private static function canonicalQuery(array $query): string
    {
        ksort($query);
        $parts = [];
        foreach ($query as $name => $value) {
            $parts[] = self::encode($name) . '=' . self::encode($value);
        }

        return implode('&', $parts);
    }

    private static function encode(string $value): string
    {
        return str_replace('%7E', '~', rawurlencode($value));
    }

    private function scope(\DateTimeImmutable $signedAt): string
    {
        return $signedAt->format('Ymd') . '/' . $this->region . '/s3/aws4_request';
    }

    private function signature(string $canonicalRequest, string $scope, \DateTimeImmutable $signedAt): string
    {
        $dateKey = hash_hmac('sha256', $signedAt->format('Ymd'), 'AWS4' . $this->secretKey, true);
        $regionKey = hash_hmac('sha256', $this->region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
        $stringToSign = self::ALGORITHM . "\n"
            . $signedAt->format('Ymd\THis\Z') . "\n"
            . $scope . "\n"
            . hash('sha256', $canonicalRequest);

        return hash_hmac('sha256', $stringToSign, $signingKey);
    }
}
