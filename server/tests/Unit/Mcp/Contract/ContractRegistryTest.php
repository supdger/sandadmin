<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Tests\Unit\Mcp\Contract;

use app\Mcp\Contract\ContractRegistry;
use app\Mcp\Contract\ModuleBlueprint;
use app\Mcp\Contract\PublishedContractHistoryException;
use app\Mcp\Contract\PublishedContractHistoryInterface;
use app\Mcp\Contract\SignedPublishedContractHistory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContractRegistryTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            self::removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
        parent::tearDown();
    }

    public function testProductionContractsAreAnExplicitSubsetOfDevelopmentMetadata(): void
    {
        $production = ModuleBlueprint::fromArray(self::minimalBlueprint('production_module', true));
        $development = ModuleBlueprint::fromArray(self::minimalBlueprint('development_module', false));
        $registry = new ContractRegistry([$production, $development], self::emptyHistory());

        self::assertSame(['production_module', 'development_module'], array_keys($registry->developmentContracts()));
        self::assertSame(['production_module'], array_keys($registry->productionContracts()));
        self::assertSame($production, $registry->productionContract('production_module'));
        self::assertNull($registry->productionContract('development_module'));
        self::assertNull($registry->productionContract('missing_module'));
    }

    public function testRegistryRejectsDuplicateModuleId(): void
    {
        $contract = ModuleBlueprint::fromArray(self::minimalBlueprint('duplicate_module', true));

        $this->expectException(InvalidArgumentException::class);
        new ContractRegistry([$contract, $contract], self::emptyHistory());
    }

    public function testRegistryRevalidatesDocumentsEvenWhenCallerClaimsTheyWereValidated(): void
    {
        $invalid = self::minimalBlueprint('invalid_module', true);
        $fields = self::arrayAt($invalid, 'fields');
        $field = self::objectAt($fields, 0);
        $field['type'] = 'vector';
        $fields[0] = $field;
        $invalid['fields'] = $fields;

        $this->expectException(InvalidArgumentException::class);
        ContractRegistry::fromValidatedDocuments([$invalid], self::emptyHistory());
    }

    public function testRegisterRejectsDerivedSensitiveMetricThatAuthorTriedToDowngrade(): void
    {
        $invalid = self::minimalBlueprint('metric_module', true);
        $invalid['fixed_metrics'] = [
            [
                'metric_id' => 'met_metric_module_total',
                'name' => '总数',
                'subject' => 'metric_module',
                'protection_subject' => 'id',
                'contribution_limit' => 1,
                'complementary_suppression_fields' => ['id'],
                'sensitive' => false,
                'free_slice_enabled' => false,
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sensitive_metric_underreported');
        ContractRegistry::fromDocuments([$invalid], self::emptyHistory());
    }

    public function testRegisterAcceptsNewVersionWhenRenamePreservesFieldId(): void
    {
        $baseline = self::minimalBlueprint('versioned_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $candidate = $baseline;
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $field = self::objectAt($fields, 1);
        $field['name'] = 'display_label';
        $fields[1] = $field;
        $candidate['fields'] = $fields;

        $registry->register($candidate);

        self::assertSame('display_label', $registry->developmentContracts()['versioned_module']->fields[1]->name);
    }

    public function testRegisterRejectsDeletingPublishedFieldWithoutTombstone(): void
    {
        $baseline = self::minimalBlueprint('delete_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $candidate = $baseline;
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        unset($fields[1]);
        $candidate['fields'] = array_values($fields);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('published_field_deleted_without_tombstone');
        $registry->register($candidate);
    }

    public function testRegisterAcceptsDeletionOnlyWithCompleteTombstone(): void
    {
        $baseline = self::minimalBlueprint('tombstone_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $candidate = $baseline;
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        unset($fields[1]);
        $candidate['fields'] = array_values($fields);
        $tombstones = self::arrayAt($candidate, 'tombstones');
        $tombstones[] = [
            'field_id' => 'fld_tombstone_module_label',
            'name' => 'label',
            'deleted_in' => '1.1.0',
        ];
        $candidate['tombstones'] = $tombstones;

        $registry->register($candidate);

        $contract = $registry->developmentContracts()['tombstone_module'];
        self::assertSame('label', $contract->tombstones['fld_tombstone_module_label']->originalName);
        self::assertSame('1.1.0', $contract->tombstones['fld_tombstone_module_label']->deletedInVersion);
    }

    public function testRegisterRejectsVersionThatDoesNotMoveForward(): void
    {
        $baseline = self::minimalBlueprint('version_gate_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $candidate = $baseline;
        $candidate['name'] = '换个名字但版本不动';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('schema_version');
        $registry->register($candidate);
    }

    public function testRegisterRejectsColdStartNonInitialVersionWithoutAuthoritativeBaseline(): void
    {
        $candidate = self::minimalBlueprint('cold_start_module', true);
        $candidate['schema_version'] = '1.1.0';
        $registry = new ContractRegistry([], self::emptyHistory());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('冷启动缺少权威已发布基线');
        $registry->register($candidate);
    }

    public function testColdStartLoadsLatestBaselineFromTrustedHistoryAndAcceptsLegalEvolution(): void
    {
        $baseline = self::minimalBlueprint('trusted_evolution_module', true);
        $fixture = $this->createSignedHistory(['trusted_evolution_module' => [$baseline]]);
        $history = new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
        $registry = new ContractRegistry([], $history);
        $candidate = $baseline;
        $candidate['schema_version'] = '1.1.0';

        $registry->register($candidate);

        self::assertSame('1.1.0', $registry->developmentContracts()['trusted_evolution_module']->schemaVersion);
    }

    public function testColdStartRejectsExpiredCallerSuppliedBaseline(): void
    {
        $expiredBaseline = self::minimalBlueprint('trusted_expired_module', true);
        $latestBaseline = $expiredBaseline;
        $latestBaseline['schema_version'] = '1.1.0';
        $fixture = $this->createSignedHistory(['trusted_expired_module' => [$expiredBaseline, $latestBaseline]]);
        $history = new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
        $registry = new ContractRegistry([], $history);
        $candidate = $latestBaseline;
        $candidate['schema_version'] = '1.2.0';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('可信发布历史最新基线不一致');
        $registry->register($candidate, $expiredBaseline);
    }

    public function testColdStartRejectsForgedCallerSuppliedBaseline(): void
    {
        $trustedBaseline = self::minimalBlueprint('trusted_forged_module', true);
        $fixture = $this->createSignedHistory(['trusted_forged_module' => [$trustedBaseline]]);
        $history = new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
        $registry = new ContractRegistry([], $history);
        $forgedBaseline = $trustedBaseline;
        $forgedFields = self::arrayAt($forgedBaseline, 'fields');
        unset($forgedFields[1]);
        $forgedBaseline['fields'] = array_values($forgedFields);
        $candidate = $forgedBaseline;
        $candidate['schema_version'] = '1.1.0';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('可信发布历史最新基线不一致');
        $registry->register($candidate, $forgedBaseline);
    }

    public function testColdStartNeverAdoptsCallerSuppliedBaselineWhenHistoryHasNoModule(): void
    {
        $callerBaseline = self::minimalBlueprint('untrusted_baseline_module', true);
        $candidate = $callerBaseline;
        $candidate['schema_version'] = '1.1.0';
        $registry = new ContractRegistry([], self::emptyHistory());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('禁止采用');
        $registry->register($candidate, $callerBaseline);
    }

    public function testColdStartAcceptsInitialPublicationWhenTrustedHistoryHasNoModule(): void
    {
        $fixture = $this->createSignedHistory([]);
        $history = new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
        $registry = new ContractRegistry([], $history);
        $initial = self::minimalBlueprint('first_publication_module', true);

        $registry->register($initial);

        self::assertSame('1.0.0', $registry->developmentContracts()['first_publication_module']->schemaVersion);
    }

    public function testRegisterRejectsWhenTrustedHistoryLookupFails(): void
    {
        $brokenHistory = new class implements PublishedContractHistoryInterface {
            /** @return array<string, mixed>|null */
            public function latestPublished(string $moduleId): ?array
            {
                throw new PublishedContractHistoryException('可信发布历史读取失败');
            }
        };
        $registry = new ContractRegistry([], $brokenHistory);
        $initial = self::minimalBlueprint('broken_history_module', true);

        $this->expectException(PublishedContractHistoryException::class);
        $registry->register($initial);
    }

    public function testSignedPublishedHistoryRejectsMissingManifest(): void
    {
        $root = $this->temporaryDirectory();

        $this->expectException(PublishedContractHistoryException::class);
        new SignedPublishedContractHistory($root, self::signingKeys()['public']);
    }

    public function testSignedPublishedHistoryRejectsCorruptedPublishedDocument(): void
    {
        $baseline = self::minimalBlueprint('corrupted_history_module', true);
        $fixture = $this->createSignedHistory(['corrupted_history_module' => [$baseline]]);
        self::writeFile($fixture['root'] . '/modules/corrupted_history_module/1-1.0.0.json', "{}\n");

        $this->expectException(PublishedContractHistoryException::class);
        new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
    }

    public function testSignedPublishedHistoryRejectsReplacedUnsignedManifest(): void
    {
        $baseline = self::minimalBlueprint('replaced_manifest_module', true);
        $fixture = $this->createSignedHistory(['replaced_manifest_module' => [$baseline]]);
        $manifestPath = $fixture['root'] . '/history.manifest.json';
        $manifestBytes = file_get_contents($manifestPath);
        if (!is_string($manifestBytes)) {
            throw new \LogicException('测试清单读取失败');
        }
        $decodedManifest = json_decode($manifestBytes, true);
        if (!is_array($decodedManifest)) {
            throw new \LogicException('测试清单解码失败');
        }
        $manifest = self::stringKeyedArray($decodedManifest);
        $modules = self::arrayAt($manifest, 'modules');
        $module = self::arrayAt($modules, 0);
        $entries = self::arrayAt($module, 'entries');
        $entry = self::objectAt($entries, 0);
        $entry['sha256'] = str_repeat('0', 64);
        $entries[0] = $entry;
        $module['entries'] = $entries;
        $modules[0] = $module;
        $manifest['modules'] = $modules;
        self::writeFile($manifestPath, self::jsonBytes($manifest));

        $this->expectException(PublishedContractHistoryException::class);
        new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
    }

    public function testSignedPublishedHistoryRejectsVersionRollback(): void
    {
        $newer = self::minimalBlueprint('rollback_history_module', true);
        $newer['schema_version'] = '1.1.0';
        $older = $newer;
        $older['schema_version'] = '1.0.0';
        $fixture = $this->createSignedHistory(['rollback_history_module' => [$newer, $older]]);

        $this->expectException(PublishedContractHistoryException::class);
        $this->expectExceptionMessage('回退');
        new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
    }

    public function testSignedPublishedHistoryRejectsSequenceGap(): void
    {
        $first = self::minimalBlueprint('gapped_history_module', true);
        $third = $first;
        $third['schema_version'] = '1.1.0';
        $fixture = $this->createSignedHistory(['gapped_history_module' => [0 => $first, 2 => $third]]);

        $this->expectException(PublishedContractHistoryException::class);
        $this->expectExceptionMessage('断档');
        new SignedPublishedContractHistory($fixture['root'], $fixture['verify_key']);
    }

    public function testCallerSuppliedBaselineCannotOverrideRegisteredHistory(): void
    {
        $baseline = self::minimalBlueprint('authoritative_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $forgedBaseline = $baseline;
        $forgedFields = self::arrayAt($forgedBaseline, 'fields');
        unset($forgedFields[1]);
        $forgedBaseline['fields'] = array_values($forgedFields);
        $candidate = $forgedBaseline;
        $candidate['schema_version'] = '1.1.0';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('权威最新发布基线');
        $registry->register($candidate, $forgedBaseline);
    }

    public function testExpiredCallerSuppliedBaselineIsRejected(): void
    {
        $baseline = self::minimalBlueprint('expired_baseline_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());
        $current = $baseline;
        $current['schema_version'] = '1.1.0';
        $registry->register($current);
        $candidate = $current;
        $candidate['schema_version'] = '1.2.0';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('权威最新发布基线');
        $registry->register($candidate, $baseline);
    }

    public function testRegisterRejectsMetricReferenceAfterSecretNeverRenameAndDowngrade(): void
    {
        $baseline = self::minimalBlueprint('locked_secret_module', true);
        $fields = self::arrayAt($baseline, 'fields');
        $fields[] = [
            'field_id' => 'fld_locked_secret_module_callback_token',
            'name' => 'callback_token',
            'type' => 'string',
            'protection' => 'secret_never',
            'semantic' => 'token',
            'comment' => '回调访问令牌',
        ];
        $baseline['fields'] = $fields;
        $registry = ContractRegistry::fromDocuments([$baseline], self::emptyHistory());

        $candidate = $baseline;
        $candidate['schema_version'] = '1.1.0';
        $candidateFields = self::arrayAt($candidate, 'fields');
        $secretIndex = count($candidateFields) - 1;
        $secretField = self::objectAt($candidateFields, $secretIndex);
        $secretField['name'] = 'callback_value';
        $secretField['protection'] = 'readable';
        unset($secretField['semantic'], $secretField['comment']);
        $candidateFields[$secretIndex] = $secretField;
        $candidate['fields'] = $candidateFields;
        $candidate['fixed_metrics'] = [
            [
                'metric_id' => 'met_locked_secret_module_total',
                'name' => '总数',
                'subject' => 'locked_secret_module',
                'protection_subject' => 'callback_value',
                'contribution_limit' => 1,
                'complementary_suppression_fields' => [],
                'sensitive' => true,
                'free_slice_enabled' => false,
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('secret_never');
        $registry->register($candidate);
    }

    private static function emptyHistory(): PublishedContractHistoryInterface
    {
        return new class implements PublishedContractHistoryInterface {
            /** @return array<string, mixed>|null */
            public function latestPublished(string $moduleId): ?array
            {
                return null;
            }
        };
    }

    /**
     * @param array<string, array<int, array<string, mixed>>> $moduleChains
     * @return array{root: string, verify_key: string}
     */
    private function createSignedHistory(array $moduleChains): array
    {
        $root = $this->temporaryDirectory();
        $keys = self::signingKeys();
        ksort($moduleChains, SORT_STRING);
        $manifestModules = [];
        if ($moduleChains !== []) {
            self::ensureDirectory($root . '/modules');
        }
        foreach ($moduleChains as $moduleId => $chain) {
            $moduleDirectory = $root . '/modules/' . $moduleId;
            self::ensureDirectory($moduleDirectory);
            $entries = [];
            foreach ($chain as $index => $document) {
                $sequence = $index + 1;
                $schemaVersion = $document['schema_version'] ?? null;
                if (!is_string($schemaVersion)) {
                    throw new \LogicException('测试夹具缺少 schema_version');
                }
                $fileName = (string) $sequence . '-' . $schemaVersion . '.json';
                $bytes = self::jsonBytes($document);
                self::writeFile($moduleDirectory . '/' . $fileName, $bytes);
                $entries[] = [
                    'sequence' => $sequence,
                    'schema_version' => $schemaVersion,
                    'sha256' => hash('sha256', $bytes),
                ];
            }
            $manifestModules[] = ['module_id' => $moduleId, 'entries' => $entries];
        }

        $payload = [
            'format' => SignedPublishedContractHistory::FORMAT,
            'modules' => $manifestModules,
        ];
        $signature = sodium_crypto_sign_detached(SignedPublishedContractHistory::canonicalJson($payload), $keys['secret']);
        $manifest = [
            'format' => SignedPublishedContractHistory::FORMAT,
            'modules' => $manifestModules,
            'signature' => base64_encode($signature),
        ];
        self::writeFile($root . '/history.manifest.json', self::jsonBytes($manifest));

        return ['root' => $root, 'verify_key' => $keys['public']];
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/sandadmin-contract-history-' . bin2hex(random_bytes(8));
        self::ensureDirectory($directory);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    /** @return array{public: non-empty-string, secret: non-empty-string} */
    private static function signingKeys(): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        return [
            'public' => $publicKey,
            'secret' => $secretKey,
        ];
    }

    private static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }
        if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \LogicException('测试临时目录创建失败');
        }
    }

    /** @param array<string, mixed> $data */
    private static function jsonBytes(array $data): string
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \LogicException('测试夹具 JSON 编码失败');
        }

        return $json . "\n";
    }

    private static function writeFile(string $path, string $bytes): void
    {
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new \LogicException('测试文件写入失败');
        }
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::removeDirectory($path);
                continue;
            }
            unlink($path);
        }
        rmdir($directory);
    }

    /** @return array<string, mixed> */
    private static function minimalBlueprint(string $moduleId, bool $productionEnabled): array
    {
        return [
            'module_id' => $moduleId,
            'schema_version' => '1.0.0',
            'name' => $moduleId,
            'permissions_prefix' => 'asset:' . $moduleId,
            'menu_path' => '/asset/' . str_replace('_', '-', $moduleId),
            'tables' => [
                'postgresql' => 'sand_' . $moduleId,
                'mysql' => 'sand_' . $moduleId,
            ],
            'primary_key' => [
                'column' => 'id',
                'strategy' => 'snowflake_bigint',
            ],
            'fields' => [
                [
                    'field_id' => 'fld_' . $moduleId . '_id',
                    'name' => 'id',
                    'type' => 'bigint',
                ],
                [
                    'field_id' => 'fld_' . $moduleId . '_label',
                    'name' => 'label',
                    'type' => 'string',
                    'protection' => 'readable',
                ],
            ],
            'tombstones' => [],
            'fixed_metrics' => [],
            'write_tier' => 'read_only',
            'production_enabled' => $productionEnabled,
        ];
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function arrayAt(array $data, int|string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new \LogicException('测试夹具缺少数组键');
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    private static function objectAt(array $data, int|string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new \LogicException('测试夹具缺少对象键');
        }
        $result = [];
        foreach ($value as $itemKey => $item) {
            $result[(string) $itemKey] = $item;
        }

        return $result;
    }
}
