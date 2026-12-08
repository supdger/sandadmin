<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Id;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Id\LegacyIdPolicy;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeGenerator;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Task\SystemClock;

final class LegacyIdPolicyTest extends TestCase
{
    private const TARGET = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';

    private string $drainFile = '';

    private string $drainFloor = '';

    protected function tearDown(): void
    {
        LegacyIdPolicy::resetForTests();
        SnowflakeRuntime::reset();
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

        /** @var array<string, mixed> $proof */
        $proof = json_decode((string) file_get_contents($this->drainFile), true, 512, JSON_THROW_ON_ERROR);
        $proof['floor'] = '999';
        file_put_contents($this->drainFile, json_encode($proof, JSON_UNESCAPED_SLASHES));
        $this->assertConfigRejected($this->validLeasedConfig(['evidence' => $this->validEvidence()]));
    }

    public function testNoAutomaticNodeAcquisition(): void
    {
        $policy = LegacyIdPolicy::fromArray($this->validLeasedConfig());
        try {
            $policy->nextFor(LegacyIdPolicy::TABLE_FILE, 'Sandadmin\\Infra\\File\\PdoFileRepository::insert');
            self::fail('未挂载发号器时不得自动取节点');
        } catch (SnowflakeConfigException) {
            $this->addToAssertionCount(1);
        }
        SnowflakeRuntime::mount(new SnowflakeGenerator(1023, new SystemClock(), 10));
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
    }

    public function testMountedPolicyIsImmutableWithinProcess(): void
    {
        $policy = LegacyIdPolicy::fromArray(['mode' => 'compat']);
        LegacyIdPolicy::mount($policy);
        self::assertSame($policy, LegacyIdPolicy::current());
        LegacyIdPolicy::mount($policy);
        $this->expectException(SnowflakeConfigException::class);
        LegacyIdPolicy::mount(LegacyIdPolicy::fromArray(['mode' => 'compat']));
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

    private function drainProofFile(string $floor): string
    {
        if ($this->drainFile !== '' && $this->drainFloor === $floor) {
            return $this->drainFile;
        }
        $this->drainFloor = $floor;
        if ($this->drainFile !== '') {
            file_put_contents($this->drainFile, json_encode([
                'target' => self::TARGET,
                'release' => LegacyIdPolicy::releaseVersion(),
                'floor' => $floor,
                'writers' => LegacyIdPolicy::writerInventoryDigest(),
                'drained_epoch_seconds' => 1_780_000_000,
            ], JSON_UNESCAPED_SLASHES));
            return $this->drainFile;
        }
        $file = tempnam(sys_get_temp_dir(), 'legacy-drain-');
        self::assertIsString($file);
        $this->drainFile = $file;
        file_put_contents($file, json_encode([
            'target' => self::TARGET,
            'release' => LegacyIdPolicy::releaseVersion(),
            'floor' => $floor,
            'writers' => LegacyIdPolicy::writerInventoryDigest(),
            'drained_epoch_seconds' => 1_780_000_000,
        ], JSON_UNESCAPED_SLASHES));
        return $file;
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
