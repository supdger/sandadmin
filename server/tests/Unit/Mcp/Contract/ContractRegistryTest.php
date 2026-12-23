<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Tests\Unit\Mcp\Contract;

use app\Mcp\Contract\ContractRegistry;
use app\Mcp\Contract\ModuleBlueprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ContractRegistryTest extends TestCase
{
    public function testProductionContractsAreAnExplicitSubsetOfDevelopmentMetadata(): void
    {
        $production = ModuleBlueprint::fromArray(self::minimalBlueprint('production_module', true));
        $development = ModuleBlueprint::fromArray(self::minimalBlueprint('development_module', false));
        $registry = new ContractRegistry([$production, $development]);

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
        new ContractRegistry([$contract, $contract]);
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
        ContractRegistry::fromValidatedDocuments([$invalid]);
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
        ContractRegistry::fromDocuments([$invalid]);
    }

    public function testRegisterAcceptsNewVersionWhenRenamePreservesFieldId(): void
    {
        $baseline = self::minimalBlueprint('versioned_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = new ContractRegistry();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('冷启动缺少权威已发布基线');
        $registry->register($candidate);
    }

    public function testCallerSuppliedBaselineCannotOverrideRegisteredHistory(): void
    {
        $baseline = self::minimalBlueprint('authoritative_module', true);
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = ContractRegistry::fromDocuments([$baseline]);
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
        $registry = ContractRegistry::fromDocuments([$baseline]);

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
