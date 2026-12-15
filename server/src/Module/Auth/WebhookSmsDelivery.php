<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\CurlOutboundClient;

/**
 * 通用 HTTPS 短信网关投递。网关契约固定为 POST JSON {phone, text}，2xx 视为受理；
 * bearer 只进请求头，验证码只进请求正文，本类不写日志。
 */
final class WebhookSmsDelivery implements PasswordResetDelivery
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly OutboundHttpClientInterface $client,
    ) {
    }

    public static function fromConfig(?OutboundHttpClientInterface $client = null): self
    {
        $recovery = function_exists('config') ? config('recovery') : null;
        $sms = is_array($recovery) && is_array($recovery['sms'] ?? null) ? $recovery['sms'] : [];
        $settings = [];
        foreach ($sms as $key => $value) {
            if (is_string($key)) {
                $settings[$key] = $value;
            }
        }

        return new self($settings, $client ?? CurlOutboundClient::fromConfig());
    }

    public function channel(): string
    {
        return 'sms';
    }

    public function available(): bool
    {
        return $this->endpoint() !== null;
    }

    public function sendResetProof(string $target, string $proof): void
    {
        $endpoint = $this->endpoint();
        if ($endpoint === null) {
            throw new PasswordResetDeliveryException(ErrorText::detail('sms_recovery_not_configured'));
        }
        $payload = json_encode([
            'phone' => $target,
            'text' => ErrorText::detail('reset_sms_text', ['code' => $proof]),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new PasswordResetDeliveryException(ErrorText::detail('sms_payload_invalid'));
        }
        $headers = ['Content-Type' => 'application/json'];
        $token = $this->text('bearer_token');
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        try {
            $response = $this->client->request(new OutboundRequest('POST', $endpoint, $headers, $payload, 1, false));
        } catch (\Throwable) {
            throw new PasswordResetDeliveryException(ErrorText::detail('reset_sms_failed'));
        }
        if ($response->status < 200 || $response->status >= 300) {
            throw new PasswordResetDeliveryException(ErrorText::detail('reset_sms_failed'));
        }
    }

    private function endpoint(): ?string
    {
        $endpoint = trim($this->text('endpoint'));
        if ($endpoint === '' || filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
        $host = strtolower(is_string($parts['host'] ?? null) ? $parts['host'] : '');
        if ($scheme === 'https') {
            return $endpoint;
        }
        if ($scheme === 'http' && ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1')) {
            return $endpoint;
        }

        return null;
    }

    private function text(string $key): string
    {
        $value = $this->config[$key] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
