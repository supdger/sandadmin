<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\IdNodeCommand;
use Sandadmin\Infra\Id\IdNodeTarget;
use Sandadmin\Infra\Id\LeasedSnowflake;
use Sandadmin\Infra\Id\LeaseWindow;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeConfig;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Tests\Support\FakeSnowflakeFactory;

final class LegacyIdPolicyTest extends TestCase
{
    private const TARGET = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private string $drainFile = '';

    private string $drainFloor = '';

    protected function setUp(): void
    {
        SnowflakeRuntime::reset();
    }

    protected function tearDown(): void
    {
        LegacyIdPolicy::resetForTests();
        SnowflakeRuntime::reset();
        SnowflakeRuntime::mount(FakeSnowflakeFactory::create());
        if ($this->drainFile !== '' && is_file($this->drainFile)) {
            unlink($this->drainFile);
        }
    }

    public function testRejectsUnverifiedFloorAndTaskActivation(): void
    {
        $valid = $this->validLeasedConfig();
        /** @var list<array<string, mixed>> $rejectedConfigs */
        $rejectedConfigs = [
            ['mode' => 'leased', 'evidence' => $this->validEvidence()],
            ['mode' => 'leased', 'floor' => '0', 'evidence' => $this->validEvidence()],
            ['mode' => 'leased', 'floor' => 'abc', 'evidence' => $this->validEvidence()],
            ['mode' => 'leased', 'floor' => '1'],
            ['mode' => 'leased', 'floor' => '1', 'evidence' => 'target=only'],
            $this->validLeasedConfig(['task_run_activation' => '1']),
            $this->validLeasedConfig(['tables' => 'sand_system_file,sand_system_task_run']),
            $this->validLeasedConfig(['tables' => 'sand_system_file']),
        ];
        foreach ($rejectedConfigs as $config) {
            $this->assertConfigRejected($config);
        }

        $policy = LegacyIdPolicy::fromArray($valid);
        self::assertTrue($policy->isLeased());
        self::assertTrue($policy->useExplicitId(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert'));
        self::assertFalse($policy->useExplicitId(LegacyIdPolicy::TABLE_TASK_RUN, 'Sandadmin\\Task\\PdoTaskStore::insert', true));
        self::assertTrue($policy->useExplicitId(LegacyIdPolicy::TABLE_TASK_RUN, LegacyIdPolicy::WRITER_USER_EXPORT_TASK, true));
        self::assertFalse($policy->useExplicitId(LegacyIdPolicy::TABLE_TASK_RUN, LegacyIdPolicy::WRITER_USER_EXPORT_TASK, false));
        self::assertNotNull($policy->evidenceReference());
    }

    public function testEvidenceMustBindTargetReleaseFloorWritersAndDrain(): void
    {
        foreach ([
            'target' => 'sha256:2222222222222222222222222222222222222222222222222222222222222222',
            'release' => '0.0.0',
            'floor' => '2',
            'writers' => 'sha256:2222222222222222222222222222222222222222222222222222222222222222',
            'drain' => 'sha256:2222222222222222222222222222222222222222222222222222222222222222',
        ] as $field => $wrong) {
            $parts = $this->evidenceParts();
            $parts[$field] = $wrong;
            $evidence = $this->joinEvidence($parts);
            $this->assertConfigRejected($this->validLeasedConfig(['evidence' => $evidence]));
        }
        $this->assertConfigRejected($this->validLeasedConfig(['target_digest' => null]));
        $this->assertConfigRejected($this->validLeasedConfig(['drain_proof_file' => null]));
        $this->assertConfigRejected($this->validLeasedConfig(['actual_watermarks' => null]));
        $mismatched = $this->actualWatermarks();
        $mismatched[LegacyIdPolicy::TABLE_FILE]['max_id'] = '1';
        $this->assertConfigRejected($this->validLeasedConfig(['actual_watermarks' => $mismatched]));

        /** @var array<string, mixed> $proof */
        $proof = json_decode((string) file_get_contents($this->drainFile), true, 512, JSON_THROW_ON_ERROR);
        $proof['floor'] = '999';
        file_put_contents($this->drainFile, json_encode($proof, JSON_UNESCAPED_SLASHES));
        $this->assertConfigRejected($this->validLeasedConfig(['evidence' => $this->validEvidence()]));
    }

    public function testDrainProofMustBindWatermarksShutdownRecoveryAndApproval(): void
    {
        $baseProof = $this->drainProof('100');
        foreach (['high-water', 'missing-table', 'bad-shutdown-reference', 'wrong-recovery', 'bad-task-writer-count'] as $case) {
            $proof = $baseProof;
            if ($case === 'high-water') {
                $proof['tables'][LegacyIdPolicy::TABLE_FILE]['max_id'] = '101';
            } elseif ($case === 'missing-table') {
                unset($proof['tables'][LegacyIdPolicy::TABLE_AUDIT_LOG]);
            } elseif ($case === 'bad-shutdown-reference') {
                $proof['writer_shutdown']['reference'] = 'bad ref';
            } elseif ($case === 'bad-task-writer-count') {
                $proof['tables'][LegacyIdPolicy::TABLE_TASK_RUN]['writer_count'] = 2;
            } else {
                $proof['recovery'] = 'other-recovery-001';
            }
            $raw = json_encode($proof, JSON_UNESCAPED_SLASHES);
            self::assertIsString($raw);
            file_put_contents($this->drainProofFile('100'), $raw);
            $parts = $this->evidenceParts('100');
            $parts['drain'] = 'sha256:' . hash('sha256', $raw);
            $this->assertConfigRejected($this->validLeasedConfig([
                'floor' => '100',
                'evidence' => $this->joinEvidence($parts),
            ]));
        }

        $raw = json_encode($baseProof, JSON_UNESCAPED_SLASHES);
        self::assertIsString($raw);
        file_put_contents($this->drainProofFile('100'), $raw);
        $parts = $this->evidenceParts('100');
        $parts['drain'] = 'sha256:' . hash('sha256', $raw);
        $policy = LegacyIdPolicy::fromArray($this->validLeasedConfig([
            'floor' => '100',
            'evidence' => $this->joinEvidence($parts),
        ]));
        self::assertTrue($policy->isLeased());
    }

    public function testRestartRequiresDurableActivationAndStableSequence(): void
    {
        $proof = $this->drainProof('100');
        $raw = json_encode($proof, JSON_UNESCAPED_SLASHES);
        self::assertIsString($raw);
        file_put_contents($this->drainProofFile('100'), $raw);
        $parts = $this->evidenceParts('100');
        $parts['drain'] = 'sha256:' . hash('sha256', $raw);
        $actual = $this->actualWatermarks();
        // PostgreSQL 显式雪花只推高 max_id，不推进 identity 序列。
        $actual[LegacyIdPolicy::TABLE_FILE] = ['max_id' => '101', 'next_value' => '1', 'sequence_stable' => true];
        $actual[LegacyIdPolicy::TABLE_TASK_RUN] = ['max_id' => '199', 'next_value' => '200', 'sequence_stable' => true];
        $base = $this->validLeasedConfig([
            'floor' => '100',
            'evidence' => $this->joinEvidence($parts),
            'actual_watermarks' => $actual,
        ]);
        // 只靠大 id 猜测已切换会把旧 writer 晚到误判成新代次。
        $this->assertConfigRejected($base);

        // 首次登记前，即使 task_run 延期激活，实读水位也不得越过上签核 floor。
        $firstActivation = $this->validLeasedConfig([
            'floor' => '100',
            'evidence' => $this->joinEvidence($parts),
        ]);
        $taskOverFloor = $this->actualWatermarks();
        $taskOverFloor[LegacyIdPolicy::TABLE_TASK_RUN] = ['max_id' => '100', 'next_value' => '101', 'sequence_stable' => true];
        $firstActivation['actual_watermarks'] = $taskOverFloor;
        $this->assertConfigRejected($firstActivation);

        $policy = LegacyIdPolicy::fromArray($base + ['activation' => $this->activation('100')]);
        self::assertTrue($policy->isLeased());

        $badBinding = $this->activation('100');
        $badBinding['target'] = 'sha256:' . str_repeat('2', 64);
        $this->assertConfigRejected($base + ['activation' => $badBinding]);

        $sequenceMoved = $actual;
        // compat 期间的默认写会推进 identity；即使 activation 登记相同，也必须重新排干签核。
        $sequenceMoved[LegacyIdPolicy::TABLE_FILE]['next_value'] = '2';
        $this->assertConfigRejected($this->validLeasedConfig([
            'floor' => '100',
            'evidence' => $this->joinEvidence($parts),
            'actual_watermarks' => $sequenceMoved,
            'activation' => $this->activation('100'),
        ]));
    }

    public function testNoAutomaticNodeAcquisition(): void
    {
        $policy = LegacyIdPolicy::fromArray($this->validLeasedConfig());
        try {
            $policy->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert');
            self::fail('未挂载发号器时不得自动取节点');
        } catch (SnowflakeUnavailableException) {
            $this->addToAssertionCount(1);
        }
        SnowflakeRuntime::mount($this->leasedGenerator());
        self::assertGreaterThan(1, $policy->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert'));
        $highFloor = LegacyIdPolicy::fromArray($this->validLeasedConfig(['floor' => (string) (PHP_INT_MAX - 1)]));
        $this->expectException(\RuntimeException::class);
        $highFloor->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert');
    }

    public function testCompatTaskMatrixKeepsExistingWriterSplit(): void
    {
        $policy = LegacyIdPolicy::fromArray(['mode' => 'compat']);
        foreach ([
            [LegacyIdPolicy::TABLE_TASK_RUN, LegacyIdPolicy::WRITER_USER_EXPORT_TASK],
            [LegacyIdPolicy::TABLE_FILE, LegacyIdPolicy::WRITER_USER_EXPORT_FILE],
            [LegacyIdPolicy::TABLE_FILE, LegacyIdPolicy::WRITER_PACKAGE_STORE],
            [LegacyIdPolicy::TABLE_SESSION, LegacyIdPolicy::WRITER_USER_SESSION],
        ] as [$table, $writer]) {
            self::assertTrue($policy->useExplicitId($table, $writer, true), $table . '/' . $writer);
            self::assertFalse($policy->useExplicitId($table, $writer, false), $table . '/pg');
        }
        self::assertFalse($policy->useExplicitId(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert', true));
        self::assertFalse($policy->useExplicitId(LegacyIdPolicy::TABLE_TASK_RUN, 'Sandadmin\\Infra\\File\\PdoCleanupQueue::enqueue', true));
        self::assertFalse($policy->useExplicitId(LegacyIdPolicy::TABLE_TASK_RUN, 'Sandadmin\\Task\\PdoTaskStore::insert', true));

        SnowflakeRuntime::mount($this->leasedGenerator());
        $floorPolicy = LegacyIdPolicy::fromArray(['mode' => 'compat', 'floor' => (string) (PHP_INT_MAX - 1)]);
        // floor 只约束 leased 切换表；回滚 compat 后不得阻断既有 MySQL 雪花写点。
        self::assertGreaterThan(1, $floorPolicy->nextFor(LegacyIdPolicy::TABLE_FILE, LegacyIdPolicy::WRITER_USER_EXPORT_FILE, true));
    }

    public function testMountedPolicyIsImmutableWithinProcess(): void
    {
        $policy = LegacyIdPolicy::fromArray(['mode' => 'compat']);
        SnowflakeRuntime::mount($this->leasedGenerator());
        LegacyIdPolicy::mount($policy);
        self::assertSame($policy, LegacyIdPolicy::current());
        LegacyIdPolicy::mount($policy);
        $this->expectException(SnowflakeConfigException::class);
        LegacyIdPolicy::mount(LegacyIdPolicy::fromArray(['mode' => 'compat']));
    }

    public function testProductionLeasedRequiresTrustedSignatureOnDrainProof(): void
    {
        $config = $this->validLeasedConfig(['app_env' => 'production']);
        $this->assertConfigRejected($config);

        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = base64_encode(sodium_crypto_sign_publickey($keypair));

        $raw = (string) file_get_contents($this->drainFile);
        $proof = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($proof);
        $canonicalPayload = $proof;
        $sort = static function (array &$data) use (&$sort): void {
            if (!array_is_list($data)) {
                ksort($data, SORT_STRING);
            }
            foreach ($data as &$value) {
                if (is_array($value)) {
                    $sort($value);
                }
            }
        };
        $sort($canonicalPayload);
        $canonical = json_encode($canonicalPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $proof['signature'] = base64_encode(sodium_crypto_sign_detached($canonical, $secret));
        $signedRaw = json_encode($proof, JSON_THROW_ON_ERROR);
        file_put_contents($this->drainFile, $signedRaw);
        $signedDigest = 'sha256:' . hash('sha256', $signedRaw);

        $parts = $this->evidenceParts('1');
        $parts['drain'] = $signedDigest;
        $signedEvidence = $this->joinEvidence($parts);
        $signedConfig = $this->validLeasedConfig([
            'app_env' => 'production',
            'signing_pubkey' => $public,
            'evidence' => $signedEvidence,
        ]);
        $policy = LegacyIdPolicy::fromArray($signedConfig);
        self::assertSame($signedEvidence, $policy->evidenceReference());

        // 篡改公钥或签名必须拒绝
        $wrongKeypair = sodium_crypto_sign_keypair();
        $wrongPublic = base64_encode(sodium_crypto_sign_publickey($wrongKeypair));
        $this->assertConfigRejected(array_merge($signedConfig, ['signing_pubkey' => $wrongPublic]));
    }

    private function leasedGenerator(): LeasedSnowflake
    {
        $wallMs = (int) floor(microtime(true) * 1000);
        $monoMs = intdiv(hrtime(true), 1_000_000);
        $endMs = $wallMs + 60_000;
        $window = new LeaseWindow(
            1023,
            str_repeat('a', 32),
            random_bytes(32),
            1,
            $wallMs - 1000,
            $endMs,
            $endMs + 5000,
            $monoMs + 65_000 - SnowflakeConfig::LOCAL_DEADLINE_MARGIN_MS,
            'test-session',
            new IdNodeTarget('postgres', 'test-server', 'test', 'public', '127.0.0.1', 5432),
            $wallMs,
            $monoMs,
        );

        return new LeasedSnowflake(
            new SnowflakeGenerator(1023),
            $window,
            new class extends IdNodeCommand {
                public function __construct()
                {
                }

                public function acquire(int $nodeId): LeaseWindow
                {
                    throw new \LogicException('测试桩不支持领取');
                }

                public function acquireAvailable(): ?LeaseWindow
                {
                    return null;
                }

                public function renew(LeaseWindow $window): LeaseWindow
                {
                    return $window;
                }

                public function release(LeaseWindow $window): void
                {
                }

                public function recover(string $evidence): void
                {
                }
            },
            10,
            getmypid() ?: 1,
        );
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function validLeasedConfig(array $override = []): array
    {
        $floorValue = $override['floor'] ?? '1';
        $floor = is_string($floorValue) || is_int($floorValue) ? (string) $floorValue : '1';
        if (($override['evidence'] ?? null) === null) {
            $override['evidence'] = $this->validEvidence($floor);
        }
        /** @var array<string, mixed> $config */
        $config = [
            'mode' => 'leased',
            'floor' => $floor,
            'target_digest' => self::TARGET,
            'drain_proof_file' => $this->drainProofFile($floor),
            'actual_watermarks' => $this->actualWatermarks(),
        ];
        foreach ($override as $key => $value) {
            $config[$key] = $value;
        }
        return $config;
    }

    private function validEvidence(string $floor = '1'): string
    {
        return $this->joinEvidence($this->evidenceParts($floor));
    }

    /** @return array<string,string> */
    private function evidenceParts(string $floor = '1'): array
    {
        return [
            'target' => self::TARGET,
            'release' => LegacyIdPolicy::releaseVersion(),
            'floor' => $floor,
            'writers' => LegacyIdPolicy::writerInventoryDigest(),
            'drain' => 'sha256:' . hash('sha256', (string) file_get_contents($this->drainProofFile($floor))),
            'recovery' => 'recovery-ref-001',
            'approval' => 'approval-ref-001',
        ];
    }

    /** @param array<string,string> $parts */
    private function joinEvidence(array $parts): string
    {
        $out = [];
        foreach ($parts as $key => $value) {
            $out[] = $key . '=' . $value;
        }
        return implode(';', $out);
    }

    /** @return array<string, array{max_id:string,next_value:string,sequence_stable:bool}> */
    private function actualWatermarks(): array
    {
        $rows = [];
        foreach (LegacyIdPolicy::listWatermarkTables() as $table) {
            $rows[$table] = ['max_id' => '0', 'next_value' => '1', 'sequence_stable' => true];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function activation(string $floor): array
    {
        $parts = $this->evidenceParts($floor);

        return [
            'version' => 1,
            'target' => $parts['target'],
            'release' => $parts['release'],
            'floor' => $floor,
            'writers' => $parts['writers'],
            'drain' => $parts['drain'],
            'recovery' => $parts['recovery'],
            'approval' => $parts['approval'],
            'activated_epoch_seconds' => 1_780_000_002,
        ];
    }

    private function drainProofFile(string $floor): string
    {
        if ($this->drainFile !== '' && $this->drainFloor === $floor) {
            return $this->drainFile;
        }
        $this->drainFloor = $floor;
        if ($this->drainFile !== '') {
            file_put_contents($this->drainFile, json_encode($this->drainProof($floor), JSON_UNESCAPED_SLASHES));
            return $this->drainFile;
        }
        $file = tempnam(sys_get_temp_dir(), 'legacy-drain-');
        self::assertIsString($file);
        $this->drainFile = $file;
        file_put_contents($file, json_encode($this->drainProof($floor), JSON_UNESCAPED_SLASHES));
        return $file;
    }

    /** @return array{version:int,target:string,release:string,floor:string,writers:string,recovery:string,approval:string,observed_epoch_seconds:int,drained_epoch_seconds:int,writer_shutdown:array{reference:string,writers:string,stopped_epoch_seconds:int},tables:array<string,array{max_id:string,next_value:string,writer_count:int}>} */
    private function drainProof(string $floor): array
    {
        $tables = [];
        foreach ([
            LegacyIdPolicy::TABLE_FILE => 3,
            LegacyIdPolicy::TABLE_SESSION => 1,
            LegacyIdPolicy::TABLE_LIFECYCLE_REQUEST => 1,
            LegacyIdPolicy::TABLE_AUDIT_LOG => 3,
            LegacyIdPolicy::TABLE_IDEMPOTENCY_KEY => 2,
            LegacyIdPolicy::TABLE_TASK_RUN => 3,
        ] as $table => $writerCount) {
            $tables[$table] = ['max_id' => '0', 'next_value' => '1', 'writer_count' => $writerCount];
        }

        return [
            'version' => 2,
            'target' => self::TARGET,
            'release' => LegacyIdPolicy::releaseVersion(),
            'floor' => $floor,
            'writers' => LegacyIdPolicy::writerInventoryDigest(),
            'recovery' => 'recovery-ref-001',
            'approval' => 'approval-ref-001',
            'observed_epoch_seconds' => 1_780_000_000,
            'drained_epoch_seconds' => 1_780_000_001,
            'writer_shutdown' => [
                'reference' => 'writer-shutdown-001',
                'writers' => LegacyIdPolicy::writerInventoryDigest(),
                'stopped_epoch_seconds' => 1_780_000_001,
            ],
            'tables' => $tables,
        ];
    }

    /** @param array<string, mixed> $config */
    private function assertConfigRejected(array $config): void
    {
        try {
            LegacyIdPolicy::fromArray($config);
        } catch (SnowflakeConfigException) {
            $this->addToAssertionCount(1);
            return;
        }
        self::fail('配置应被拒绝：' . json_encode($config, JSON_UNESCAPED_UNICODE));
    }
}
