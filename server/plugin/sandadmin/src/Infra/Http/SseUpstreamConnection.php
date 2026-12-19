<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Http;

use Sandadmin\Domain\Http\OutboundException;

/** 非阻塞上游 HTTP/SSE 连接；先经 SSRF 闸门解析并钉住 IP，TLS 仍校验原主机名。 */
final class SseUpstreamConnection
{
    private const MAX_BUFFER_BYTES = 1048576;

    /** @var resource|null */
    private mixed $socket = null;
    private string $writeBuffer = '';
    private string $readBuffer = '';
    private string $headerBuffer = '';
    private bool $headersDone = false;
    private bool $chunked = false;
    private ?int $contentLength = null;
    private int $bodyBytes = 0;
    private ?int $chunkRemaining = null;
    private bool $finished = false;
    private bool $failed = false;
    private bool $cryptoDone = false;
    private int $status = 0;
    private readonly float $started;

    /** @param array<string, string> $headers */
    public function __construct(
        private readonly string $url,
        string $method,
        array $headers,
        ?string $body,
        private readonly OutboundAddressGate $gate,
        private readonly \Closure $onData,
        private readonly \Closure $onDone,
        private readonly \Closure $onError,
        private readonly int $timeoutSeconds = 45,
    ) {
        $this->started = microtime(true);
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || !is_string($parts['scheme'] ?? null)) {
            throw new OutboundException('url_invalid', 'ssrf');
        }
        $ips = $gate->resolve($url);
        $ip = $ips[0] ?? '';
        if ($ip === '') {
            throw new OutboundException('dns_failed', 'ssrf');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme === 'http') {
            foreach ($ips as $resolvedIp) {
                if (!OutboundAddressGate::isNonPublicIp($resolvedIp)) {
                    throw new OutboundException('http_public_forbidden', 'ssrf');
                }
            }
        }
        $host = strtolower($parts['host']);
        $peerName = rtrim($host, '.');
        if (strlen($peerName) > 2 && $peerName[0] === '[' && str_ends_with($peerName, ']')) {
            $peerName = substr($peerName, 1, -1);
        }
        $port = isset($parts['port']) ? $parts['port'] : ($scheme === 'https' ? 443 : 80);
        $targetHost = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $ip . ']' : $ip;
        $transport = 'tcp';
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $peerName,
            'SNI_enabled' => true,
            'allow_self_signed' => false,
        ];
        $caFile = self::configuredCaFile();
        if ($caFile !== null) {
            $ssl['cafile'] = $caFile;
        }
        $context = stream_context_create(['ssl' => $ssl]);
        $socket = @stream_socket_client(
            $transport . '://' . $targetHost . ':' . $port,
            $errorNumber,
            $errorText,
            3,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );
        if (!is_resource($socket)) {
            throw new OutboundException('connect_failed', 'transport');
        }
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->cryptoDone = $scheme !== 'https';
        $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';
        if (is_string($parts['query'] ?? null)) {
            $path .= '?' . $parts['query'];
        }
        if (preg_match('/[\x00-\x20\x7F]/', $path) === 1) {
            $this->close();
            throw new OutboundException('path_invalid', 'transport');
        }
        $lines = [$method . ' ' . $path . ' HTTP/1.1', 'Host: ' . $host . ($port !== 80 && $port !== 443 ? ':' . $port : '')];
        foreach ($headers as $name => $value) {
            if (preg_match('/^[a-zA-Z0-9-]{1,64}$/', $name) !== 1 || strpbrk($value, "\r\n") !== false) {
                $this->close();
                throw new OutboundException('header_invalid', 'transport');
            }
            $lines[] = $name . ': ' . $value;
        }
        $body ??= '';
        $lines[] = 'Connection: close';
        $lines[] = 'Content-Length: ' . strlen($body);
        $this->writeBuffer = implode("\r\n", $lines) . "\r\n\r\n" . $body;
    }

    public function tick(): void
    {
        if ($this->finished || $this->failed) {
            return;
        }
        if (microtime(true) - $this->started > $this->timeoutSeconds) {
            $this->error('timeout', 'timeout');
            return;
        }
        $socket = $this->socket;
        if (!is_resource($socket)) {
            return;
        }
        if (!$this->cryptoDone) {
            $enabled = @stream_socket_enable_crypto(
                $socket,
                true,
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            );
            if ($enabled === true) {
                $this->cryptoDone = true;
            } elseif ($enabled === false) {
                $this->error('transport', 'tls_handshake');
                return;
            } else {
                return;
            }
        }
        if ($this->writeBuffer !== '') {
            $written = @fwrite($socket, $this->writeBuffer);
            if (is_int($written) && $written > 0) {
                $this->writeBuffer = substr($this->writeBuffer, $written);
            }
        }
        for ($round = 0; $round < 4; $round++) {
            $bytes = @fread($socket, 16384);
            if (!is_string($bytes) || $bytes === '') {
                break;
            }
            $this->readBuffer .= $bytes;
            if (strlen($this->readBuffer) > self::MAX_BUFFER_BYTES) {
                $this->error('transport', 'body_too_large');
                return;
            }
            $this->drain();
            if ($this->finished || $this->failed) {
                return;
            }
        }
        if (!is_resource($socket)) {
            return;
        }
        if (feof($socket)) {
            if (!$this->headersDone || $this->chunked || ($this->contentLength !== null && $this->bodyBytes < $this->contentLength)) {
                $this->error('transport', 'closed_early');
                return;
            }
            $this->finish();
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->writeBuffer = '';
        $this->readBuffer = '';
        $this->headerBuffer = '';
    }

    private static function configuredCaFile(): ?string
    {
        if (!function_exists('config')) {
            return null;
        }
        $raw = config('plugin.sandadmin.outbound');
        if (!is_array($raw)) {
            return null;
        }
        $caFile = $raw['tls_ca_file'] ?? null;
        if (!is_string($caFile)) {
            return null;
        }
        $trimmed = trim($caFile);

        return $trimmed === '' ? null : $trimmed;
    }

    public function active(): bool
    {
        return !$this->finished && !$this->failed && is_resource($this->socket);
    }

    public function abort(string $kind, string $message): void
    {
        $this->error($kind, $message);
    }

    private function drain(): void
    {
        if (!$this->headersDone) {
            $end = strpos($this->readBuffer, "\r\n\r\n");
            if ($end === false) {
                if (strlen($this->readBuffer) > 65536) {
                    $this->error('transport', 'headers_too_large');
                }
                return;
            }
            $this->headerBuffer = substr($this->readBuffer, 0, $end);
            $this->readBuffer = substr($this->readBuffer, $end + 4);
            $lines = explode("\r\n", $this->headerBuffer);
            $statusLine = array_shift($lines);
            if (preg_match('/^HTTP\/1\.[01]\s+([0-9]{3})\b/', $statusLine, $match) !== 1) {
                $this->error('transport', 'response_invalid');
                return;
            }
            $this->status = (int) $match[1];
            foreach ($lines as $line) {
                if (stripos($line, 'transfer-encoding:') === 0 && stripos($line, 'chunked') !== false) {
                    $this->chunked = true;
                }
                if (stripos($line, 'content-length:') === 0) {
                    $length = trim(substr($line, 15));
                    $this->contentLength = ctype_digit($length) ? (int) $length : null;
                }
            }
            $this->headersDone = true;
            if ($this->status < 200 || $this->status >= 300) {
                $kind = $this->status === 429 ? 'rate_limited' : 'provider';
                $this->error($kind, $this->status === 429 ? 'rate_limited' : 'bad_status');
                return;
            }
        }
        if ($this->chunked) {
            $this->drainChunks();
            return;
        }
        if ($this->readBuffer !== '') {
            $bytes = $this->readBuffer;
            $this->readBuffer = '';
            $this->bodyBytes += strlen($bytes);
            if ($this->bodyBytes > self::MAX_BUFFER_BYTES) {
                $this->error('transport', 'body_too_large');
                return;
            }
            ($this->onData)($bytes);
        }
        if ($this->contentLength !== null && $this->bodyBytes >= $this->contentLength) {
            $this->finish();
        }
    }

    private function drainChunks(): void
    {
        while (!$this->finished && !$this->failed) {
            if ($this->chunkRemaining === null) {
                $end = strpos($this->readBuffer, "\r\n");
                if ($end === false) {
                    return;
                }
                $line = substr($this->readBuffer, 0, $end);
                $this->readBuffer = substr($this->readBuffer, $end + 2);
                $sizeText = trim((string) explode(';', $line, 2)[0]);
                if (!ctype_xdigit($sizeText)) {
                    $this->error('transport', 'chunk_invalid');
                    return;
                }
                $chunkSize = hexdec($sizeText);
                if (!is_int($chunkSize) || $chunkSize > 1048576) {
                    $this->error('transport', 'chunk_size_invalid');
                    return;
                }
                $this->chunkRemaining = $chunkSize;
                if ($this->chunkRemaining === 0) {
                    $this->finish();
                    return;
                }
            }
            if (strlen($this->readBuffer) < $this->chunkRemaining + 2) {
                return;
            }
            $bytes = substr($this->readBuffer, 0, $this->chunkRemaining);
            $terminator = substr($this->readBuffer, $this->chunkRemaining, 2);
            if ($terminator !== "\r\n") {
                $this->error('transport', 'chunk_invalid');
                return;
            }
            $this->readBuffer = substr($this->readBuffer, $this->chunkRemaining + 2);
            $this->chunkRemaining = null;
            if ($bytes !== '') {
                $this->bodyBytes += strlen($bytes);
                if ($this->bodyBytes > self::MAX_BUFFER_BYTES) {
                    $this->error('transport', 'body_too_large');
                    return;
                }
                ($this->onData)($bytes);
            }
        }
    }

    private function finish(): void
    {
        if ($this->finished || $this->failed) {
            return;
        }
        $this->finished = true;
        $this->close();
        ($this->onDone)();
    }

    private function error(string $kind, string $message): void
    {
        if ($this->failed || $this->finished) {
            return;
        }
        $this->failed = true;
        $this->close();
        ($this->onError)($kind, $message, $this->status);
    }
}
