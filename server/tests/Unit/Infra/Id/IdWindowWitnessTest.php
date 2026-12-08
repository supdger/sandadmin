<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Http\OutboundHttpClientInterface;
use Sandadmin\Domain\Http\OutboundRequest;
use Sandadmin\Domain\Http\OutboundResponse;
use Sandadmin\Infra\Id\HttpIdWindowWitness;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Infra\Id\WitnessRegistration;
use Sandadmin\Infra\Id\WitnessReserve;
use Sandadmin\Tests\Support\IdTestFactory;

/** HTTP 见证客户端：固定路径、严格载荷、目标/代次/操作绑定；错误响应不得变成重试旁路。 */
final class IdWindowWitnessTest extends TestCase
{
    /** @param list<OutboundResponse> $responses
     * @return array{0:HttpIdWindowWitness,1:QueueOutboundClient}
     */
    private function witness(array $responses): array
    {
        $client = new QueueOutboundClient($responses);

        return [new HttpIdWindowWitness($client, 'https://witness.invalid', 'test-domain', IdTestFactory::target()), $client];
    }

    /** @param array<string, mixed> $payload */
    private static function response(array $payload, int $status = 200): OutboundResponse
    {
        return new OutboundResponse($status, [], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function domainPayload(int $generation = 1, string $state = 'active'): array
    {
        return [
            'domain_key' => 'test-domain',
            'generation' => (string) $generation,
            'state' => $state,
            'target' => IdTestFactory::target()->toArray(),
            'deployments' => [
                'test-deployment' => ['allocation_mode' => 'fixed', 'range_start' => '100', 'range_end' => '109'],
            ],
        ];
    }

    public function testReadDomainUsesFixedLinearPathAndValidatesPayload(): void
    {
        [$witness, $client] = $this->witness([self::response(self::domainPayload())]);
        $domain = $witness->readDomain();
        self::assertSame(1, $domain->generation);
        self::assertSame('/v1/idgen/domains/test-domain', parse_url((string) $client->requests[0]->url, PHP_URL_PATH));
        self::assertSame('GET', $client->requests[0]->method);
        self::assertFalse($client->requests[0]->retry);
    }

    public function testGenerationTypeMismatchIsUnknownNotCoerced(): void
    {
        $payload = self::domainPayload();
        $payload['generation'] = '01x';
        [$witness] = $this->witness([self::response($payload)]);
        try {
            $witness->readDomain();
            self::fail('错误代次载荷必须拒绝');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WitnessUnknown, $error->reason);
        }
    }

    public function testTargetMismatchIsPrimaryUnavailable(): void
    {
        $payload = self::domainPayload();
        $target = $payload['target'];
        if (!is_array($target)) {
            self::fail('测试载荷 target 必须是数组');
        }
        $target['server_id'] = 'other-cluster';
        $payload['target'] = $target;
        [$witness] = $this->witness([self::response($payload)]);
        try {
            $witness->readDomain();
            self::fail('目标不符必须拒绝');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::PrimaryUnavailable, $error->reason);
        }
    }

    public function testReserveSendsDecimalStringsAndRequiresExactEcho(): void
    {
        $echo = [
            'operation_id' => str_repeat('c', 32),
            'new_until_ms' => '1767225610000',
            'generation' => '1',
            'target' => IdTestFactory::target()->toArray(),
        ];
        [$witness, $client] = $this->witness([self::response($echo)]);
        $operation = new WitnessReserve(1, IdTestFactory::target(), 100, null, 1767225610000, str_repeat('c', 32));
        $witness->reserve($operation);
        $body = json_decode((string) $client->requests[0]->body, true);
        if (!is_array($body)) {
            self::fail('请求体必须是 JSON 对象');
        }
        self::assertSame('1', $body['generation']);
        self::assertSame('100', $body['node_id']);
        self::assertNull($body['expected_until_ms']);
        self::assertSame('1767225610000', $body['new_until_ms']);
        self::assertSame(1, $client->requests[0]->maxAttempts);
        self::assertFalse($client->requests[0]->retry);
    }

    public function testReserveEchoMismatchRejectsWithoutRetry(): void
    {
        $echo = [
            'operation_id' => str_repeat('d', 32),
            'new_until_ms' => '1767225610000',
            'generation' => '1',
            'target' => IdTestFactory::target()->toArray(),
        ];
        [$witness, $client] = $this->witness([self::response($echo)]);
        try {
            $witness->reserve(new WitnessReserve(1, IdTestFactory::target(), 100, null, 1767225610000, str_repeat('c', 32)));
            self::fail('操作回显不符必须拒绝');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WitnessUnknown, $error->reason);
        }
        self::assertCount(1, $client->requests);
    }

    public function testConflictFrozenRedirectAndMalformedPayloadAreTyped(): void
    {
        foreach ([409 => SnowflakeUnavailableReason::Conflict, 423 => SnowflakeUnavailableReason::Frozen, 302 => SnowflakeUnavailableReason::WitnessUnknown] as $status => $reason) {
            [$witness] = $this->witness([new OutboundResponse($status, [], '{}')]);
            try {
                $witness->readDomain();
                self::fail('非 200 状态必须拒绝');
            } catch (SnowflakeUnavailableException $error) {
                self::assertSame($reason, $error->reason);
            }
        }
        [$witness] = $this->witness([new OutboundResponse(200, [], 'not-json')]);
        $this->expectException(SnowflakeUnavailableException::class);
        $witness->readDomain();
    }

    public function testNodeRejectsWatermarkRollback(): void
    {
        $payload = [
            'node_id' => '100',
            'generation' => '1',
            'state' => 'active',
            'target' => IdTestFactory::target()->toArray(),
            'deployment_key' => 'test-deployment',
            'allocation_mode' => 'fixed',
            'confirmed_until_ms' => '2000',
            'reserved_until_ms' => '1000',
            'pending' => null,
        ];
        [$witness] = $this->witness([self::response($payload)]);
        try {
            $witness->readNode(100);
            self::fail('见证水位回退必须拒绝');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WitnessUnknown, $error->reason);
        }
    }

    public function testAuthorizeRegistrationUsesSeparateWitnessFirstEndpoint(): void
    {
        $token = str_repeat('ab', 32);
        $echo = ['generation' => '1', 'target' => IdTestFactory::target()->toArray(), 'authorization_token' => $token];
        [$witness, $client] = $this->witness([self::response($echo)]);
        $registration = new WitnessRegistration('test-domain', 1, IdTestFactory::target(), 'test-deployment', 'fixed', 100, 109, IdTestFactory::registrationEvidence());
        self::assertSame($token, $witness->authorizeRegistration($registration));
        self::assertSame('/v1/idgen/domains/test-domain/authorize-register', parse_url((string) $client->requests[0]->url, PHP_URL_PATH));
        $body = json_decode((string) $client->requests[0]->body, true);
        self::assertIsArray($body);
        self::assertSame('test-deployment', $body['deployment_key']);
    }

    public function testProductionAttestationUsesDedicatedEndpoint(): void
    {
        $echo = ['generation' => '1', 'target' => IdTestFactory::target()->toArray()];
        [$witness, $client] = $this->witness([self::response($echo)]);
        $registration = new WitnessRegistration('test-domain', 1, IdTestFactory::target(), 'test-deployment', 'fixed', 100, 109, IdTestFactory::registrationEvidence());
        $witness->attestProduction(IdTestFactory::registrationEvidence(), $registration);
        self::assertSame('/v1/idgen/domains/test-domain/production-attestation', parse_url((string) $client->requests[0]->url, PHP_URL_PATH));
    }

    public function testAuthorizeRejectsMalformedToken(): void
    {
        $echo = ['generation' => '1', 'target' => IdTestFactory::target()->toArray(), 'authorization_token' => 'bad'];
        [$witness] = $this->witness([self::response($echo)]);
        $registration = new WitnessRegistration('test-domain', 1, IdTestFactory::target(), 'test-deployment', 'fixed', 100, 109, IdTestFactory::registrationEvidence());
        $this->expectException(SnowflakeUnavailableException::class);
        $witness->authorizeRegistration($registration);
    }

    public function testAuthorizeRecoveryUsesWitnessFirstEndpointAndSendsWatermarks(): void
    {
        $token = str_repeat('cd', 32);
        $echo = ['generation' => '2', 'target' => IdTestFactory::target()->toArray(), 'authorization_token' => $token];
        [$witness, $client] = $this->witness([self::response($echo)]);
        self::assertSame($token, $witness->authorizeRecovery(IdTestFactory::recoveryEvidence(), 2, [100 => 1767225610000, 101 => 1767225620000], IdTestFactory::target()));
        self::assertSame('/v1/idgen/domains/test-domain/authorize-recover', parse_url((string) $client->requests[0]->url, PHP_URL_PATH));
        $body = json_decode((string) $client->requests[0]->body, true);
        self::assertIsArray($body);
        self::assertSame('2', $body['expected_generation']);
        self::assertSame(IdTestFactory::target()->toArray(), $body['target']);
        self::assertSame([
            ['node_id' => '100', 'until_ms' => '1767225610000'],
            ['node_id' => '101', 'until_ms' => '1767225620000'],
        ], $body['watermarks']);
    }

    public function testRecoverSendsOneTimeAuthorizationToken(): void
    {
        $token = str_repeat('ef', 32);
        $echo = ['generation' => '2', 'target' => IdTestFactory::target()->toArray()];
        [$witness, $client] = $this->witness([self::response($echo)]);
        $witness->recover(IdTestFactory::recoveryEvidence(), 2, [100 => 1767225610000], IdTestFactory::target(), $token);
        $body = json_decode((string) $client->requests[0]->body, true);
        self::assertIsArray($body);
        self::assertSame($token, $body['authorization_token']);
    }

    public function testGenerationIntegerIsRejectedBecauseContractRequiresDecimalString(): void
    {
        $payload = self::domainPayload();
        $payload['generation'] = 1;
        [$witness] = $this->witness([self::response($payload)]);
        try {
            $witness->readDomain();
            self::fail('JSON 数字代次必须拒绝，契约要求十进制字符串');
        } catch (SnowflakeUnavailableException $error) {
            self::assertSame(SnowflakeUnavailableReason::WitnessUnknown, $error->reason);
        }
    }


    public function testNumericDeploymentKeyIsNormalizedAfterJsonDecode(): void
    {
        $payload = self::domainPayload();
        $payload['deployments'] = ['123' => ['allocation_mode' => 'lease', 'range_start' => '100', 'range_end' => '109']];
        [$witness] = $this->witness([self::response($payload)]);
        $deployment = $witness->readDomain()->deployment('123');
        self::assertNotNull($deployment);
        self::assertSame('lease', $deployment['allocation_mode']);
    }

    public function testFrozenDomainMayCarryOldTargetForAuthorizedRecovery(): void
    {
        $payload = self::domainPayload(2, 'frozen');
        $target = $payload['target'];
        if (!is_array($target)) {
            self::fail('测试载荷 target 必须是数组');
        }
        $target['server_id'] = 'old-primary';
        $payload['target'] = $target;
        [$witness] = $this->witness([self::response($payload)]);
        $domain = $witness->readDomain();
        self::assertSame('frozen', $domain->state);
        self::assertFalse($domain->target->sameAs(IdTestFactory::target()));
    }
}

/** 测试出站队列：只记录请求并按序返回响应，不实现任何自动重试。 */
final class QueueOutboundClient implements OutboundHttpClientInterface
{
    /** @var list<OutboundRequest> */
    public array $requests = [];

    /** @param list<OutboundResponse> $responses */
    public function __construct(private array $responses)
    {
    }

    public function request(OutboundRequest $request): OutboundResponse
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);
        if (!$response instanceof OutboundResponse) {
            throw new \RuntimeException('测试响应队列已空');
        }

        return $response;
    }
}
