<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Ai\AiIdSource;
use Sandadmin\Domain\Crypto\KeyProviderInterface;
use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Infra\Http\OutboundAddressGate;

/** 供应商配置服务：加密落库、响应脱敏、连通性探测与 SSRF 拦截收口。 */
final readonly class AiProviderService
{
    public function __construct(
        private AiProviderRepository $providers,
        private KeyProviderInterface $keys,
        private AiIdSource $ids,
        private OutboundHttpClientInterface $client,
        private OutboundAddressGate $gate,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string|int|bool>
     */
    public function create(int $orgId, int $actorId, array $body): array
    {
        $input = $this->input($body, true, $orgId);
        if ($this->providers->nameExists($orgId, $input['name'])) {
            throw AiModuleException::invalid(['name' => [ErrorText::detail('ai_provider_name_taken')]]);
        }
        if ($input['key_ciphertext'] === null || $input['key_last4'] === null) {
            throw AiModuleException::invalid(['api_key' => [ErrorText::detail('ai_api_key_required')]]);
        }
        $status = $input['status'];
        if ($status === null) {
            throw new \RuntimeException('provider create status missing');
        }
        $config = $this->providers->create($this->ids->next(), $orgId, $actorId, [
            'name' => $input['name'],
            'driver' => $input['driver'],
            'endpoint' => $input['endpoint'],
            'model' => $input['model'],
            'key_ciphertext' => $input['key_ciphertext'],
            'key_last4' => $input['key_last4'],
            'status' => $status,
        ]);

        return $config->publicArray();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string|int|bool>
     */
    public function update(int $orgId, int $actorId, int $id, array $body): array
    {
        $current = $this->require($id, $orgId);
        $expectedVersion = AiInput::version($body);
        if ($expectedVersion !== $current->version) {
            throw AiModuleException::conflict(ErrorText::detail('ai_provider_concurrent_conflict'));
        }
        $input = $this->input($body, false, $orgId);
        if ($input['key_ciphertext'] === null && self::origin($input['endpoint']) !== self::origin($current->endpoint)) {
            throw AiModuleException::invalid(['api_key' => [ErrorText::detail('ai_api_key_required')]]);
        }
        if ($this->providers->nameExists($orgId, $input['name'], $id)) {
            throw AiModuleException::invalid(['name' => [ErrorText::detail('ai_provider_name_taken')]]);
        }
        $saved = $this->providers->update($current, $actorId, $input);

        return $saved->publicArray();
    }

    /** @return list<array{id:string,name:string,driver:string,model:string,status:int}> */
    public function listEnabledOptions(int $orgId): array
    {
        $items = [];
        foreach ($this->providers->list($orgId) as $config) {
            if ($config->status !== 1) {
                continue;
            }
            $items[] = [
                'id' => (string) $config->id,
                'name' => $config->name,
                'driver' => $config->driver,
                'model' => $config->model,
                'status' => $config->status,
            ];
        }

        return $items;
    }

    /** @return list<array<string, string|int|bool>> */
    public function list(int $orgId): array
    {
        $items = [];
        foreach ($this->providers->list($orgId) as $config) {
            $items[] = $config->publicArray();
        }

        return $items;
    }

    public function delete(int $orgId, int $actorId, int $id): void
    {
        $this->providers->softDelete($this->require($id, $orgId), $actorId);
    }

    /** @return array{ok: bool, latency_ms: int, message: string, status: int} */
    public function test(int $orgId, int $id): array
    {
        $config = $this->require($id, $orgId);
        $secret = $this->secret($config);
        $started = microtime(true);
        try {
            $url = $this->modelsUrl($config->endpoint);
            $parts = parse_url($url);
            $scheme = is_array($parts) && is_string($parts['scheme'] ?? null) ? strtolower($parts['scheme']) : '';
            $ips = $this->gate->resolve($url);
            if ($scheme === 'http') {
                foreach ($ips as $ip) {
                    if (!OutboundAddressGate::isNonPublicIp($ip)) {
                        throw new OutboundException('http_public_forbidden', 'ssrf');
                    }
                }
            }
            $response = $this->client->request(new OutboundRequest(
                'GET',
                $url,
                $this->headers($config->driver, $secret),
                null,
                1,
                false,
                8000,
            ));
            $latency = max(1, (int) round((microtime(true) - $started) * 1000));
            if ($response->status >= 200 && $response->status < 300) {
                return ['ok' => true, 'latency_ms' => $latency, 'message' => ErrorText::detail('ai_probe_success'), 'status' => $response->status];
            }

            return ['ok' => false, 'latency_ms' => $latency, 'message' => $this->statusText($response->status), 'status' => $response->status];
        } catch (OutboundException $error) {
            $latency = max(1, (int) round((microtime(true) - $started) * 1000));
            $message = match ($error->kind()) {
                'ssrf' => ErrorText::detail('ai_probe_ssrf'),
                'timeout' => ErrorText::detail('ai_probe_timeout'),
                default => ErrorText::detail('ai_probe_network'),
            };

            return ['ok' => false, 'latency_ms' => $latency, 'message' => $message, 'status' => 0];
        }
    }

    public function require(int $id, int $orgId): AiProviderConfig
    {
        $config = $this->providers->find($id, $orgId);
        if (!$config instanceof AiProviderConfig) {
            throw AiModuleException::notFound(ErrorText::detail('ai_provider_not_found'));
        }

        return $config;
    }

    public function secret(AiProviderConfig $config): string
    {
        return $this->keys->unwrapKey($config->keyCiphertext, 'ai-org-' . $config->orgId);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{name:string,driver:string,endpoint:string,model:string,key_ciphertext:?string,key_last4:?string,status:?int}
     */
    private function input(array $body, bool $create, int $orgId): array
    {
        $name = AiInput::text($body, 'name', 64);
        $driver = AiInput::text($body, 'driver', 32);
        $endpoint = AiInput::text($body, 'endpoint', 512);
        $model = AiInput::text($body, 'model', 128);
        if ($name === null || $driver === null || $endpoint === null || $model === null) {
            throw AiModuleException::invalid(['name' => [ErrorText::detail('ai_provider_incomplete')]]);
        }
        if (!in_array($driver, ['openai', 'anthropic'], true)) {
            throw AiModuleException::invalid(['driver' => [ErrorText::detail('ai_provider_driver_invalid')]]);
        }
        $endpoint = $this->endpoint($endpoint);
        $status = array_key_exists('status', $body) ? AiInput::status($body) : ($create ? 1 : null);
        $secret = AiInput::text($body, 'api_key', 512, $create);
        $cipher = null;
        $last4 = null;
        if ($secret !== null) {
            if (mb_strlen($secret) < 8 || str_contains($secret, ' ')) {
                throw AiModuleException::invalid(['api_key' => [ErrorText::detail('ai_api_key_invalid')]]);
            }
            $cipher = $this->keys->wrapKey($secret, 'ai-org-' . $orgId);
            $last4 = substr($secret, -4);
        } elseif ($create) {
            throw AiModuleException::invalid(['api_key' => [ErrorText::detail('ai_api_key_required')]]);
        }

        return [
            'name' => $name,
            'driver' => $driver,
            'endpoint' => $endpoint,
            'model' => $model,
            'key_ciphertext' => $cipher,
            'key_last4' => $last4,
            'status' => $status,
        ];
    }


    private function endpoint(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_invalid')]]);
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_scheme_invalid')]]);
        }
        try {
            $ips = $this->gate->resolve($endpoint);
        } catch (\Sandadmin\Domain\Http\OutboundException) {
            throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_ssrf')]]);
        }
        if ($scheme === 'http') {
            foreach ($ips as $ip) {
                if (!OutboundAddressGate::isNonPublicIp($ip)) {
                    throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_scheme_invalid')]]);
                }
            }
        }

        return $endpoint;
    }

    private static function origin(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            return $endpoint;
        }
        $scheme = strtolower($parts['scheme']);
        $host = rtrim(strtolower($parts['host']), '.');
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . $host . ':' . $port;
    }

    /** @return array<string, string> */
    private function headers(string $driver, string $secret): array
    {
        if ($driver === 'anthropic') {
            return [
                'x-api-key' => $secret,
                'anthropic-version' => '2023-06-01',
                'accept' => 'application/json',
            ];
        }

        return ['authorization' => 'Bearer ' . $secret, 'accept' => 'application/json'];
    }

    private function modelsUrl(string $endpoint): string
    {
        $parts = parse_url(rtrim($endpoint, '/'));
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            throw AiModuleException::invalid(['endpoint' => [ErrorText::detail('ai_provider_endpoint_invalid')]]);
        }
        $path = rtrim(is_string($parts['path'] ?? null) ? $parts['path'] : '', '/');
        if (!str_ends_with($path, '/v1')) {
            $path .= '/v1';
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port . $path . '/models';
    }

    private function statusText(int $status): string
    {
        return match (true) {
            $status === 401, $status === 403 => ErrorText::detail('ai_probe_unauthorized'),
            $status === 404 => ErrorText::detail('ai_probe_not_found'),
            $status === 429 => ErrorText::detail('ai_probe_rate_limited'),
            $status >= 500 => ErrorText::detail('ai_probe_server_error'),
            default => ErrorText::detail('ai_probe_bad_status', ['status' => (string) $status]),
        };
    }
}
