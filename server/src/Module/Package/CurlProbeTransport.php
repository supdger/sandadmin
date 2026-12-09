<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\CurlOutboundClient;

/**
 * 回环出站探测。只放行字面回环地址：不解析 DNS、不接受任意主机名，
 * 任何外部更新源地址在这一层直接被拒（防 SSRF、防变相在线更新）。
 * 传输走统一出站客户端（src/Infra/Http），超时口径沿用旧实现：
 * 连接 1 秒、整体 3 秒、不跟跳转、不重试；回环地址进 SSRF 白名单。
 */
final class CurlProbeTransport implements ProbeTransport
{
    private const CONNECT_TIMEOUT_MS = 1000;

    private const TOTAL_TIMEOUT_MS = 3000;

    private const ALLOWED_HOSTS = ['127.0.0.1', 'localhost', '::1', '[::1]'];

    private ?OutboundHttpClientInterface $client;

    /** @var array<int, OutboundHttpClientInterface> */
    private array $clients = [];

    public function __construct(?OutboundHttpClientInterface $client = null)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string}
     */
    public function get(string $url, array $headers): array
    {
        $parts = self::loopbackParts($url);
        if ($parts === null) {
            throw new \InvalidArgumentException('探测目标不是本机回环地址，已拒绝发起请求');
        }
        try {
            $response = $this->outbound($parts['port'])->request(new OutboundRequest('GET', $url, $headers));
        } catch (OutboundException $error) {
            throw new \RuntimeException('回环请求失败：' . $error->getMessage(), 0, $error);
        }

        return ['status' => $response->status, 'body' => $response->body];
    }

    private function outbound(int $port): OutboundHttpClientInterface
    {
        if ($this->client !== null) {
            return $this->client;
        }

        return $this->clients[$port] ??= CurlOutboundClient::fromConfig([
            'connect_timeout_ms' => self::CONNECT_TIMEOUT_MS,
            'read_timeout_ms' => self::TOTAL_TIMEOUT_MS,
            'total_timeout_ms' => self::TOTAL_TIMEOUT_MS,
            'max_attempts' => 1,
            'allow_private_hosts' => self::ALLOWED_HOSTS,
            'allowed_ports' => [$port],
            // 回环自检不是外部下游：即使 Redis 不可用，也不能让离线更新检查误报。
            'circuit' => ['enabled' => false],
            // 禁用代理：回环探测绝不允许被环境变量代理转发到外部
            'proxy' => '',
        ]);
    }

    public static function isLoopbackUrl(string $url): bool
    {
        return self::loopbackParts($url) !== null;
    }

    /** @return array{scheme:string,host:string,port:int}|null */
    private static function loopbackParts(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || !self::isLoopbackHost($parts['host'])) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => $parts['host'], 'port' => $port];
    }

    private static function isLoopbackHost(string $host): bool
    {
        $lower = strtolower($host);
        if ($lower === 'localhost' || $lower === '::1' || $lower === '[::1]') {
            return true;
        }
        if (filter_var($lower, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return str_starts_with($lower, '127.');
        }

        return false;
    }
}
