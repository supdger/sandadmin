<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Id\IdControlEvidence;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\IdWindowWitness;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Infra\Id\SnowflakeUnavailableReason;
use Sandadmin\Infra\Id\WitnessDomain;
use Sandadmin\Infra\Id\WitnessNode;
use Sandadmin\Infra\Id\WitnessPending;
use Sandadmin\Infra\Id\WitnessRegistration;
use Sandadmin\Infra\Id\WitnessReserve;
use Sandadmin\Infra\Id\WitnessSeal;

/**
 * 集成测试用文件持久见证端：状态独立于业务库，跨对象重开仍保留；
 * 每次操作在 flock 内完成读改写，不用内存替身冒充外部见证事实。
 *
 * @phpstan-type PendingArray array{operation_id:string,new_until_ms:int,deadline_mono_ms:int}
 * @phpstan-type NodeArray array{confirmed:int|null,reserved:int|null,pending:PendingArray|null,sealed:array<string,array{0:int,1:int}>}
 * @phpstan-type TargetArray array{dialect:string,server_id:string,database:string,schema:string,host:string,port:int}
 * @phpstan-type DeploymentArray array{allocation_mode:string,range_start:int,range_end:int}
 * @phpstan-type RecoveryArray array{evidence:string,generation:int,watermarks_json:string,target:TargetArray}
 * @phpstan-type StateArray array{generation:int,state:string,target:TargetArray,deployments:array<string,DeploymentArray>,nodes:array<int|string,NodeArray>,mono_ms:int,reserve_log:array<string,array<string,mixed>>,registration_authorizations:array<string,array<string,mixed>>,recovery_authorizations:array<string,RecoveryArray>}
 */
final class FileIdWitness implements IdWindowWitness
{
    private readonly string $file;

    public function __construct(
        IdNodeTarget $target,
        private readonly string $domainKey = 'test-domain',
        ?string $file = null,
    ) {
        $this->file = $file ?? sys_get_temp_dir() . '/sandadmin-id-witness-' . bin2hex(random_bytes(8)) . '.json';
        $this->transact(static function (array $state): array {
            return ['result' => null, 'state' => $state];
        }, $target);
    }

    public function __destruct()
    {
        $this->delete();
    }

    public function readDomain(): WitnessDomain
    {
        return $this->transact(function (array $state): array {
            $this->expirePending($state);
            $result = new WitnessDomain(
                $this->domainKey,
                $state['generation'],
                $state['state'],
                IdNodeTarget::fromArray($state['target']),
                $state['deployments'],
            );

            return ['result' => $result, 'state' => $state];
        });
    }

    public function readNode(int $nodeId): WitnessNode
    {
        return $this->transact(function (array $state) use ($nodeId): array {
            $this->expirePending($state);
            $key = (string) $nodeId;
            $node = $state['nodes'][$key] ?? null;
            if ($node === null) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端节点未登记');
            }
            [$deployment, $mode] = $this->deploymentFor($state, $nodeId);
            $pending = null;
            if (is_array($node['pending'])) {
                $pending = new WitnessPending($node['pending']['operation_id'], $node['pending']['new_until_ms'], $node['pending']['deadline_mono_ms']);
            }
            $result = new WitnessNode(
                $nodeId,
                $state['generation'],
                $state['state'],
                IdNodeTarget::fromArray($state['target']),
                $deployment,
                $mode,
                $node['confirmed'],
                $node['reserved'],
                $pending,
            );

            return ['result' => $result, 'state' => $state];
        });
    }

    public function reserve(WitnessReserve $operation): void
    {
        $this->transact(function (array $state) use ($operation): array {
            $this->expirePending($state);
            $this->assertActive($state, $operation->generation, $operation->target);
            $key = (string) $operation->nodeId;
            $payload = $operation->payload();
            $logged = $state['reserve_log'][$operation->operationId] ?? null;
            if (is_array($logged)) {
                if ($logged !== $payload) {
                    throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '同一操作 ID 绑定不同 reserve 载荷');
                }

                return ['result' => null, 'state' => $state];
            }
            $node = $state['nodes'][$key] ?? null;
            if ($node === null
                || is_array($node['pending'])
                || $node['confirmed'] !== $operation->expectedUntilMs
                || $node['reserved'] !== $operation->expectedUntilMs
                || $operation->newUntilMs <= (int) $operation->expectedUntilMs) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端 reserve 条件冲突');
            }
            $node['reserved'] = $operation->newUntilMs;
            $node['pending'] = [
                'operation_id' => $operation->operationId,
                'new_until_ms' => $operation->newUntilMs,
                'deadline_mono_ms' => $state['mono_ms'] + 2000,
            ];
            $state['nodes'][$key] = $node;
            $state['reserve_log'][$operation->operationId] = $payload;

            return ['result' => null, 'state' => $state];
        });
    }

    public function seal(WitnessSeal $operation): void
    {
        $this->transact(function (array $state) use ($operation): array {
            $this->expirePending($state);
            $this->assertActive($state, $operation->generation, $operation->target);
            $key = (string) $operation->nodeId;
            $node = $state['nodes'][$key] ?? null;
            if ($node === null) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端 seal 节点未登记');
            }
            $pending = $node['pending'];
            if (!is_array($pending) || $pending['operation_id'] !== $operation->operationId || $pending['new_until_ms'] !== $operation->newUntilMs) {
                $sealed = $node['sealed'][$operation->operationId] ?? null;
                if ($sealed === [$operation->nodeId, $operation->newUntilMs]) {
                    return ['result' => null, 'state' => $state];
                }
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端 seal 条件冲突');
            }
            if ($pending['deadline_mono_ms'] < $state['mono_ms']) {
                $state['state'] = 'frozen';
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, '见证端 pending 超期冻结');
            }
            $node['confirmed'] = $node['reserved'];
            $node['pending'] = null;
            $node['sealed'][$operation->operationId] = [$operation->nodeId, $operation->newUntilMs];
            $state['nodes'][$key] = $node;

            return ['result' => null, 'state' => $state];
        });
    }

    public function authorizeRegistration(WitnessRegistration $registration): string
    {
        return $this->transact(function (array $state) use ($registration): array {
            $this->assertRegistrationEvidence($state, $registration);
            $token = hash('sha256', $registration->evidence . '|' . $registration->deploymentKey . '|' . $registration->rangeStart . '-' . $registration->rangeEnd);
            $state['registration_authorizations'][$token] = $registration->payload();

            return ['result' => $token, 'state' => $state];
        });
    }

    public function attestProduction(string $evidence, WitnessRegistration $registration): void
    {
        $this->transact(function (array $state) use ($evidence, $registration): array {
            $this->assertRegistrationBinding($state, $registration);
            IdControlEvidence::assertProductionAdmission($evidence, IdNodeTarget::fromArray($state['target']), self::configFor($registration));

            return ['result' => null, 'state' => $state];
        });
    }

    public function register(WitnessRegistration $registration): void
    {
        $this->transact(function (array $state) use ($registration): array {
            $this->assertRegistrationEvidence($state, $registration);
            $expected = $state['registration_authorizations'][$registration->authorizationToken] ?? null;
            if (!is_array($expected) || ($expected['deployment_key'] ?? null) !== $registration->deploymentKey) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '登记缺少见证端预先授权');
            }
            unset($state['registration_authorizations'][$registration->authorizationToken]);
            for ($node = $registration->rangeStart; $node <= $registration->rangeEnd; $node++) {
                foreach ($state['deployments'] as $deployment) {
                    if ($node >= $deployment['range_start'] && $node <= $deployment['range_end']) {
                        throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端登记号段重叠');
                    }
                }
                $state['nodes'][(string) $node] ??= ['confirmed' => null, 'reserved' => null, 'pending' => null, 'sealed' => []];
            }
            $state['deployments'][$registration->deploymentKey] = [
                'allocation_mode' => $registration->allocationMode,
                'range_start' => $registration->rangeStart,
                'range_end' => $registration->rangeEnd,
            ];

            return ['result' => null, 'state' => $state];
        });
    }

    public function freeze(string $evidence, int $expectedGeneration): void
    {
        $this->transact(function (array $state) use ($evidence, $expectedGeneration): array {
            if ($expectedGeneration !== $state['generation']) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '冻结代次不符');
            }
            IdControlEvidence::assertFreeze($evidence, IdNodeTarget::fromArray($state['target']), $this->domainKey);
            $state['state'] = 'frozen';
            $state['generation']++;

            return ['result' => null, 'state' => $state];
        });
    }

    public function authorizeRecovery(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target): string
    {
        return $this->transact(function (array $state) use ($evidence, $expectedGeneration, $untilByNode, $target): array {
            $this->assertRecoveryState($state, $evidence, $expectedGeneration, $target);
            $watermarks = self::canonicalWatermarks($untilByNode);
            $watermarksJson = self::watermarksJson($watermarks);
            $token = hash('sha256', $evidence . '|' . $expectedGeneration . '|' . $watermarksJson);
            $state['recovery_authorizations'][$token] = [
                'evidence' => $evidence,
                'generation' => $expectedGeneration,
                'watermarks_json' => $watermarksJson,
                'target' => $target->toArray(),
            ];

            return ['result' => $token, 'state' => $state];
        });
    }

    public function recover(string $evidence, int $expectedGeneration, array $untilByNode, IdNodeTarget $target, string $authorizationToken = ''): void
    {
        $this->transact(function (array $state) use ($evidence, $expectedGeneration, $untilByNode, $target, $authorizationToken): array {
            $this->assertRecoveryState($state, $evidence, $expectedGeneration, $target);
            $watermarks = self::canonicalWatermarks($untilByNode);
            $watermarksJson = self::watermarksJson($watermarks);
            $expected = $state['recovery_authorizations'][$authorizationToken] ?? null;
            if (!is_array($expected)
                || $expected['evidence'] !== $evidence
                || $expected['generation'] !== $expectedGeneration
                || $expected['watermarks_json'] !== $watermarksJson
                || !IdNodeTarget::fromArray($expected['target'])->sameAs($target)) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复缺少见证端预先授权');
            }
            unset($state['recovery_authorizations'][$authorizationToken]);
            foreach ($watermarks as $nodeId => $until) {
                $key = (string) $nodeId;
                $node = $state['nodes'][$key] ?? null;
                if ($node !== null) {
                    $node['confirmed'] = max($node['confirmed'] ?? 0, $until);
                    $node['reserved'] = max($node['reserved'] ?? 0, $until);
                    $node['pending'] = null;
                    $state['nodes'][$key] = $node;
                }
            }
            $state['target'] = $target->toArray();
            $state['state'] = 'active';
            $state['generation']++;

            return ['result' => null, 'state' => $state];
        });
    }

    public function advance(int $ms): void
    {
        if ($ms < 0) {
            throw new \InvalidArgumentException('见证端测试时钟不得回退');
        }
        $this->transact(static function (array $state) use ($ms): array {
            $state['mono_ms'] += $ms;

            return ['result' => null, 'state' => $state];
        });
    }

    public function delete(): void
    {
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    /** @param StateArray $state */
    private function assertRegistrationEvidence(array $state, WitnessRegistration $registration): void
    {
        $this->assertRegistrationBinding($state, $registration);
        IdControlEvidence::assertRegistration($registration->evidence, IdNodeTarget::fromArray($state['target']), self::configFor($registration));
    }

    /** @param StateArray $state */
    private function assertRegistrationBinding(array $state, WitnessRegistration $registration): void
    {
        if ($registration->domainKey !== $this->domainKey || !$registration->target->sameAs(IdNodeTarget::fromArray($state['target']))) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '登记域或物理目标与见证端不符');
        }
    }

    private static function configFor(WitnessRegistration $registration): SnowflakeConfig
    {
        try {
            return SnowflakeConfig::fromArray([
                'allocation_mode' => $registration->allocationMode,
                'domain_key' => $registration->domainKey,
                'deployment_key' => $registration->deploymentKey,
                'node_range' => (string) $registration->rangeStart . '-' . (string) $registration->rangeEnd,
                'node_id' => $registration->allocationMode === 'fixed' ? (string) $registration->rangeStart : '',
                'max_clock_backwards_ms' => '10',
                'registry_url' => 'pgsql://registry.invalid/sand_test?sslmode=verify-full&connect_timeout=2',
                'witness_url' => 'https://witness.invalid',
                'witness_ca' => '/tmp/test-ca.pem',
                'witness_cert' => '/tmp/test-cert.pem',
                'witness_key' => '/tmp/test-key.pem',
            ]);
        } catch (SnowflakeConfigException $error) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端登记配置非法', $error);
        }
    }

    /** @param StateArray $state */
    private function assertRecoveryState(array $state, string $evidence, int $expectedGeneration, IdNodeTarget $target): void
    {
        if ($expectedGeneration !== $state['generation'] || $state['state'] !== 'frozen') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复代次或冻结状态不符');
        }
        IdControlEvidence::assertRecovery($evidence, $target, $this->domainKey);
    }

    /** @param StateArray $state */
    private function assertActive(array $state, int $generation, IdNodeTarget $target): void
    {
        if ($state['state'] !== 'active') {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Frozen, '见证端发号域冻结');
        }
        if ($generation !== $state['generation'] || !$target->sameAs(IdNodeTarget::fromArray($state['target']))) {
            throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端代次或目标不符');
        }
    }

    /**
     * @param StateArray $state
     * @return array{0:string,1:string}
     */
    private function deploymentFor(array $state, int $nodeId): array
    {
        foreach ($state['deployments'] as $key => $deployment) {
            if ($nodeId >= $deployment['range_start'] && $nodeId <= $deployment['range_end']) {
                return [(string) $key, $deployment['allocation_mode']];
            }
        }
        throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '见证端节点无部署归属');
    }

    /** @param StateArray $state */
    private function expirePending(array &$state): void
    {
        foreach ($state['nodes'] as $node) {
            $pending = $node['pending'];
            if (is_array($pending) && $pending['deadline_mono_ms'] < $state['mono_ms']) {
                $state['state'] = 'frozen';
                return;
            }
        }
    }

    /**
     * @param array<int, int> $untilByNode
     * @return array<int, int>
     */
    private static function canonicalWatermarks(array $untilByNode): array
    {
        foreach ($untilByNode as $node => $until) {
            if ($node < 0 || $until < 0) {
                throw new SnowflakeUnavailableException(SnowflakeUnavailableReason::Conflict, '恢复水位形状非法');
            }
        }
        ksort($untilByNode);

        return $untilByNode;
    }

    /** @param array<int, int> $watermarks */
    private static function watermarksJson(array $watermarks): string
    {
        $rows = [];
        foreach ($watermarks as $node => $until) {
            $rows[] = ['node_id' => $node, 'until_ms' => $until];
        }

        return json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @template T
     * @param callable(StateArray):array{result:T,state:StateArray} $operation
     * @return T
     */
    private function transact(callable $operation, ?IdNodeTarget $initialTarget = null): mixed
    {
        $handle = fopen($this->file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException('无法打开见证端测试状态文件');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('无法锁定见证端测试状态文件');
            }
            rewind($handle);
            $raw = stream_get_contents($handle);
            if ($raw === false) {
                throw new \RuntimeException('无法读取见证端测试状态文件');
            }
            $state = $raw === '' ? $this->initialState($initialTarget) : self::decodeState($raw);
            $outcome = $operation($state);
            $state = $outcome['state'];
            $json = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            rewind($handle);
            if (ftruncate($handle, 0) === false || fwrite($handle, $json) === false || fflush($handle) === false) {
                throw new \RuntimeException('无法写入见证端测试状态文件');
            }

            return $outcome['result'];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return StateArray */
    private function initialState(?IdNodeTarget $target): array
    {
        if (!$target instanceof IdNodeTarget) {
            throw new \RuntimeException('首次打开见证端测试状态必须提供目标');
        }

        return [
            'generation' => 1,
            'state' => 'active',
            'target' => $target->toArray(),
            'deployments' => [],
            'nodes' => [],
            'mono_ms' => 0,
            'reserve_log' => [],
            'registration_authorizations' => [],
            'recovery_authorizations' => [],
        ];
    }

    /** @return StateArray */
    private static function decodeState(string $raw): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('见证端测试状态不是合法 JSON', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('见证端测试状态形状非法');
        }
        $generation = self::intValue($decoded['generation'] ?? null, 'generation');
        $state = self::stringValue($decoded['state'] ?? null, 'state');
        if (!in_array($state, ['active', 'frozen'], true)) {
            throw new \RuntimeException('见证端测试状态机非法');
        }
        $targetValue = $decoded['target'] ?? null;
        if (!is_array($targetValue)) {
            throw new \RuntimeException('见证端测试目标缺失');
        }
        $target = IdNodeTarget::fromArray($targetValue)->toArray();
        $deployments = [];
        $rawDeployments = $decoded['deployments'] ?? null;
        if (!is_array($rawDeployments)) {
            throw new \RuntimeException('见证端测试部署缺失');
        }
        foreach ($rawDeployments as $key => $item) {
            if (!is_string($key) || !is_array($item)) {
                throw new \RuntimeException('见证端测试部署形状非法');
            }
            $deployments[$key] = [
                'allocation_mode' => self::stringValue($item['allocation_mode'] ?? null, 'allocation_mode'),
                'range_start' => self::intValue($item['range_start'] ?? null, 'range_start'),
                'range_end' => self::intValue($item['range_end'] ?? null, 'range_end'),
            ];
        }
        $nodes = [];
        $rawNodes = $decoded['nodes'] ?? null;
        if (!is_array($rawNodes)) {
            throw new \RuntimeException('见证端测试节点缺失');
        }
        foreach ($rawNodes as $key => $item) {
            if (!is_array($item)) {
                throw new \RuntimeException('见证端测试节点形状非法');
            }
            $key = (string) $key;
            $pendingValue = $item['pending'] ?? null;
            $pending = null;
            if ($pendingValue !== null) {
                if (!is_array($pendingValue)) {
                    throw new \RuntimeException('见证端测试 pending 形状非法');
                }
                $pending = [
                    'operation_id' => self::stringValue($pendingValue['operation_id'] ?? null, 'operation_id'),
                    'new_until_ms' => self::intValue($pendingValue['new_until_ms'] ?? null, 'new_until_ms'),
                    'deadline_mono_ms' => self::intValue($pendingValue['deadline_mono_ms'] ?? null, 'deadline_mono_ms'),
                ];
            }
            $sealed = [];
            $rawSealed = $item['sealed'] ?? null;
            if (!is_array($rawSealed)) {
                throw new \RuntimeException('见证端测试 sealed 缺失');
            }
            foreach ($rawSealed as $operation => $pair) {
                if (!is_string($operation) || !is_array($pair) || count($pair) !== 2) {
                    throw new \RuntimeException('见证端测试 sealed 形状非法');
                }
                $sealed[$operation] = [self::intValue($pair[0] ?? null, 'sealed.node'), self::intValue($pair[1] ?? null, 'sealed.until')];
            }
            $nodes[$key] = [
                'confirmed' => self::nullableIntValue($item['confirmed'] ?? null, 'confirmed'),
                'reserved' => self::nullableIntValue($item['reserved'] ?? null, 'reserved'),
                'pending' => $pending,
                'sealed' => $sealed,
            ];
        }

        return [
            'generation' => $generation,
            'state' => $state,
            'target' => $target,
            'deployments' => $deployments,
            'nodes' => $nodes,
            'mono_ms' => self::intValue($decoded['mono_ms'] ?? null, 'mono_ms'),
            'reserve_log' => self::mapValue($decoded['reserve_log'] ?? null, 'reserve_log'),
            'registration_authorizations' => self::mapValue($decoded['registration_authorizations'] ?? null, 'registration_authorizations'),
            'recovery_authorizations' => self::recoveryMap($decoded['recovery_authorizations'] ?? null),
        ];
    }

    /** @return array<string,array<string,mixed>> */
    private static function mapValue(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw new \RuntimeException('见证端测试 ' . $field . ' 缺失');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || !is_array($item)) {
                throw new \RuntimeException('见证端测试 ' . $field . ' 形状非法');
            }
            $entry = [];
            foreach ($item as $entryKey => $entryValue) {
                if (!is_string($entryKey)) {
                    throw new \RuntimeException('见证端测试 ' . $field . ' 键非法');
                }
                $entry[$entryKey] = $entryValue;
            }
            $result[$key] = $entry;
        }

        return $result;
    }

    /** @return array<string,RecoveryArray> */
    private static function recoveryMap(mixed $value): array
    {
        if (!is_array($value)) {
            throw new \RuntimeException('见证端测试 recovery_authorizations 缺失');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key) || !is_array($item) || !is_array($item['target'] ?? null)) {
                throw new \RuntimeException('见证端测试恢复授权形状非法');
            }
            $result[$key] = [
                'evidence' => self::stringValue($item['evidence'] ?? null, 'evidence'),
                'generation' => self::intValue($item['generation'] ?? null, 'generation'),
                'watermarks_json' => self::stringValue($item['watermarks_json'] ?? null, 'watermarks_json'),
                'target' => IdNodeTarget::fromArray($item['target'])->toArray(),
            ];
        }

        return $result;
    }

    private static function intValue(mixed $value, string $field): int
    {
        if (!is_int($value)) {
            throw new \RuntimeException('见证端测试字段 ' . $field . ' 类型非法');
        }

        return $value;
    }

    private static function nullableIntValue(mixed $value, string $field): ?int
    {
        if ($value === null) {
            return null;
        }

        return self::intValue($value, $field);
    }

    private static function stringValue(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('见证端测试字段 ' . $field . ' 类型非法');
        }

        return $value;
    }
}
