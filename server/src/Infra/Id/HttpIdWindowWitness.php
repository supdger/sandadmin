<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

use Sandadmin\Domain\Http\OutboundException;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Domain\Http\OutboundResponse;

/**
 * 独立见证端 HTTPS JSON 客户端。传输层统一走 Infra/Http 出站端口；
 * 本类只做固定路径、严格 JSON 形状、目标/代次/操作绑定和状态码语义。
 */
final class HttpIdWindowWitness implements IdWindowWitness
{
    private readonly string $baseUrl;

    public function __construct(
        private readonly OutboundHttpClientInterface $client,
        string $witnessUrl,
        private readonly string $domainKey,
        private readonly IdNodeTarget $expectedTarget,
    ) {
        $parts = parse_url(rtrim($witnessUrl, '/'));
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('见证端 URL 必须是无凭据、query 和 fragment 的 HTTPS 根地址');
        }
        $this->baseUrl = rtrim($witnessUrl, '/');
    }

    public function readDomain(): WitnessDomain
    {
        $payload = $this->json('GET', $this->domainPath(''), null);

        return $this->domain($payload);
    }

    public function readNode(int $nodeId): WitnessNode
    {
        $payload = $this->json('GET', $this->domainPath('/nodes/' . $nodeId), null);

        return $this->node($payload, $nodeId);
    }

    public function reserve(WitnessReserve $operation): void
    {
        $payload = $this->json('POST', $this->domainPath('/nodes/' . $operation->nodeId . '/reserve'), $operation->payload());
        $this->operationEcho($payload, $operation->operationId, $operation->newUntilMs, $operation->generation);
    }

    public function seal(WitnessSeal $operation): void
    {
        $payload = $this->json('POST', $this->domainPath('/nodes/' . $operation->nodeId . '/seal'), $operation->payload());
        $this->operationEcho($payload, $operation->operationId, $operation->newUntilMs, $operation->generation);
    }

    public function authorizeRegistration(WitnessRegistration $registration): string
    {
        $payload = $this->json('POST', $this->domainPath('/authorize-register'), $registration->payload());
        $this->controlEcho($payload, $registration->expectedGeneration);
        $token = $payload['authorization_token'] ?? null;
        if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端登记授权令牌非法');
        }

        return $token;
    }

    public function attestProduction(string $evidence, WitnessRegistration $registration): void
    {
        $body = $registration->payload();
        $body['evidence'] = $evidence;
        $payload = $this->json('POST', $this->domainPath('/production-attestation'), $body);
        $this->controlEcho($payload, $registration->expectedGeneration);
    }

    public function authorizeRecovery(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target): string
    {
        $payload = $this->json('POST', $this->domainPath('/authorize-recover'), [
            'evidence' => $evidence,
            'expected_generation' => (string) $expectedGeneration,
            'watermarks' => self::watermarkPayload($untilByNode),
            'target' => $target->toArray(),
        ]);
        $this->controlEcho($payload, $expectedGeneration);
        $token = $payload['authorization_token'] ?? null;
        if (!is_string($token) || preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端恢复授权令牌非法');
        }

        return $token;
    }

    public function register(WitnessRegistration $registration): void
    {
        $payload = $this->json('POST', $this->domainPath('/register'), $registration->payload());
        $this->controlEcho($payload, $registration->expectedGeneration);
    }

    public function freeze(string $evidence, int $expectedGeneration): void
    {
        $payload = $this->json('POST', $this->domainPath('/freeze'), [
            'evidence' => $evidence,
            'expected_generation' => (string) $expectedGeneration,
        ]);
        $this->controlEcho($payload, $expectedGeneration);
    }

    public function recover(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target, string $authorizationToken = ''): void
    {
        $payload = $this->json('POST', $this->domainPath('/recover'), [
            'evidence' => $evidence,
            'expected_generation' => (string) $expectedGeneration,
            'watermarks' => self::watermarkPayload($untilByNode),
            'target' => $target->toArray(),
            'authorization_token' => $authorizationToken,
        ]);
        $this->controlEcho($payload, $expectedGeneration);
    }

    /**
     * @param array<int, int> $untilByNode
     * @return list<array{node_id:string,until_ms:string}>
     */
    private static function watermarkPayload(array $untilByNode): array
    {
        $watermarks = [];
        foreach ($untilByNode as $nodeId => $untilMs) {
            $watermarks[] = ['node_id' => (string) $nodeId, 'until_ms' => (string) $untilMs];
        }

        return $watermarks;
    }

    private function domainPath(string $suffix): string
    {
        return '/v1/idgen/domains/' . rawurlencode($this->domainKey) . $suffix;
    }

    /** @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, ?array $body): array
    {
        $jsonBody = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证请求 JSON 编码失败');
        }
        try {
            $response = $this->client->request(new OutboundRequest(
                $method,
                $this->baseUrl . $path,
                ['accept' => 'application/json', 'content-type' => 'application/json'],
                $jsonBody,
                1,
                false,
            ));
        } catch (OutboundException $error) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端响应结果不明', $error);
        }

        return $this->payloadFor($response);
    }

    /** @return array<string, mixed> */
    private function payloadFor(OutboundResponse $response): array
    {
        if ($response->status === 409) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端条件冲突');
        }
        if ($response->status === 423) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, '见证端发号域已冻结');
        }
        if ($response->status !== 200 || $response->truncated) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端响应状态或长度不合规');
        }
        $payload = json_decode($response->body, true);
        if (!is_array($payload)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端响应不是合法 JSON 对象');
        }
        $object = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端响应 JSON 键非法');
            }
            $object[$key] = $value;
        }

        return $object;
    }

    /** @param array<string, mixed> $payload */
    private function domain(array $payload): WitnessDomain
    {
        $domainKey = $payload['domain_key'] ?? null;
        $generation = self::decimal($payload['generation'] ?? null, 'generation');
        $state = $payload['state'] ?? null;
        $target = $this->target($payload['target'] ?? null, $state !== 'frozen');
        if ($domainKey !== $this->domainKey || !in_array($state, ['active', 'frozen'], true)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端域响应绑定或状态非法');
        }
        $rawDeployments = $payload['deployments'] ?? null;
        if (!is_array($rawDeployments)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端部署登记缺失或类型非法');
        }
        $deployments = [];
        foreach ($rawDeployments as $key => $item) {
            if (!is_array($item)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端部署登记形状非法');
            }
            $deploymentKey = (string) $key;
            $mode = $item['allocation_mode'] ?? null;
            $start = self::decimal($item['range_start'] ?? null, 'range_start');
            $end = self::decimal($item['range_end'] ?? null, 'range_end');
            if (!in_array($mode, ['fixed', 'lease'], true) || $start < 0 || $end < $start || $end > SnowflakeGenerator::NODE_MAX
                || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $deploymentKey) !== 1) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端部署归属或号段非法');
            }
            $deployments[$deploymentKey] = ['allocation_mode' => $mode, 'range_start' => $start, 'range_end' => $end];
        }

        return new WitnessDomain($domainKey, $generation, $state, $target, $deployments);
    }

    /** @param array<string, mixed> $payload */
    private function node(array $payload, int $expectedNode): WitnessNode
    {
        $nodeId = self::decimal($payload['node_id'] ?? null, 'node_id');
        $generation = self::decimal($payload['generation'] ?? null, 'generation');
        $state = $payload['state'] ?? null;
        $deploymentKey = $payload['deployment_key'] ?? null;
        $mode = $payload['allocation_mode'] ?? null;
        $target = $this->target($payload['target'] ?? null, $state !== 'frozen');
        if ($nodeId !== $expectedNode || !in_array($state, ['active', 'frozen'], true) || !is_string($deploymentKey)
            || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $deploymentKey) !== 1 || !in_array($mode, ['fixed', 'lease'], true)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端节点响应绑定或归属非法');
        }
        $confirmed = self::nullableDecimal($payload['confirmed_until_ms'] ?? null, 'confirmed_until_ms');
        $reserved = self::nullableDecimal($payload['reserved_until_ms'] ?? null, 'reserved_until_ms');
        foreach ([$confirmed, $reserved] as $watermark) {
            if ($watermark !== null && ($watermark < SnowflakeGenerator::EPOCH_MS || $watermark >= SnowflakeGenerator::LIMIT_MS)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端水位超出编码毫秒边界');
            }
        }
        if ($confirmed !== null && $reserved !== null && $reserved < $confirmed) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端水位出现回退');
        }
        $pending = null;
        $rawPending = $payload['pending'] ?? null;
        if ($rawPending !== null) {
            if (!is_array($rawPending)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端 pending 形状非法');
            }
            $operationId = $rawPending['operation_id'] ?? null;
            $until = self::decimal($rawPending['new_until_ms'] ?? null, 'pending.new_until_ms');
            $deadline = self::decimal($rawPending['deadline_mono_ms'] ?? null, 'pending.deadline_mono_ms');
            if (!is_string($operationId) || preg_match('/^[0-9a-f]{32}$/', $operationId) !== 1) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端 pending 操作 ID 非法');
            }
            $pending = new WitnessPending($operationId, $until, $deadline);
        }

        return new WitnessNode($nodeId, $generation, $state, $target, $deploymentKey, $mode, $confirmed, $reserved, $pending);
    }

    /** @param array<string, mixed> $payload */
    private function operationEcho(array $payload, string $operationId, int $newUntilMs, int $generation): void
    {
        $echoOperation = $payload['operation_id'] ?? null;
        $echoUntil = self::decimal($payload['new_until_ms'] ?? null, 'new_until_ms');
        $echoGeneration = self::decimal($payload['generation'] ?? null, 'generation');
        $target = $this->target($payload['target'] ?? null);
        if ($echoOperation !== $operationId || $echoUntil !== $newUntilMs || $echoGeneration !== $generation) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端操作确认与请求绑定不一致');
        }
    }

    /** @param array<string, mixed> $payload */
    private function controlEcho(array $payload, int $expectedGeneration): void
    {
        $generation = self::decimal($payload['generation'] ?? null, 'generation');
        $target = $this->target($payload['target'] ?? null);
        if ($generation < $expectedGeneration) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端控制操作代次回退');
        }
    }

    private function target(mixed $value, bool $mustMatch = true): IdNodeTarget
    {
        if (!is_array($value)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端目标身份缺失');
        }
        try {
            $target = IdNodeTarget::fromArray($value);
        } catch (\InvalidArgumentException $error) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, '见证端目标身份非法', $error);
        }
        if ($mustMatch && !$target->sameAs($this->expectedTarget)) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::PrimaryUnavailable, '见证端目标与当前权威写主不符');
        }

        return $target;
    }

    private static function decimal(mixed $value, string $field): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::WitnessUnknown, sprintf('见证端字段 %s 不是十进制整数字符串', $field));
    }

    private static function nullableDecimal(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }

        return self::decimal($value, $field);
    }
}
