<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Tests\Unit\Mcp\Contract;

use app\Mcp\Contract\BlueprintValidator;
use app\Mcp\Contract\ContractSchema;
use app\Mcp\Contract\DatabaseTypeMap;
use app\Mcp\Contract\FieldProtection;
use app\Mcp\Contract\ModuleBlueprint;
use app\Mcp\Contract\ValidationError;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class BlueprintValidatorTest extends TestCase
{
    private BlueprintValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new BlueprintValidator();
    }

    public function testExampleBlueprintPassesAndParsesCompletely(): void
    {
        $blueprint = self::exampleBlueprint();

        self::assertSame([], $this->errorCodes($blueprint));
        $contract = ModuleBlueprint::fromArray($blueprint);
        self::assertSame('device_repair', $contract->moduleId);
        self::assertSame('sand_device_repair_order', $contract->postgresqlTable);
        self::assertSame('sand_device_repair_order', $contract->mysqlTable);
        self::assertCount(12, $contract->fields);
        self::assertCount(2, $contract->fixedMetrics);
        self::assertSame('fld_device_repair_legacy_contact', array_key_first($contract->tombstones));
    }

    public function testPermissionPrefixAllowsUnderscoredPluginDomain(): void
    {
        $blueprint = self::exampleBlueprint();
        $blueprint['permissions_prefix'] = 'sand_asset:device_repair';

        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testUnknownPropertiesAreRejectedAtEveryFrozenObjectLayer(): void
    {
        $blueprint = self::exampleBlueprint();
        $blueprint['protection_typo'] = 'readable';
        $fields = self::arrayAt($blueprint, 'fields');
        $firstField = self::objectAt($fields, 0);
        $firstField['protectoin'] = 'readable';
        $fields[0] = $firstField;
        $blueprint['fields'] = $fields;
        $primaryKey = self::objectAt($blueprint, 'primary_key');
        $primaryKey['strategi'] = 'snowflake_bigint';
        $blueprint['primary_key'] = $primaryKey;

        $codes = $this->errorCodes($blueprint);

        self::assertContains('unknown_property', $codes);
        self::assertGreaterThanOrEqual(3, count(array_keys($codes, 'unknown_property', true)));
    }

    public function testUnclassifiedFieldDefaultsToInternalOnlyDenial(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 5);
        unset($field['protection']);
        $fields[5] = $field;
        $blueprint['fields'] = $fields;

        self::assertSame([], $this->errorCodes($blueprint));
        $contract = ModuleBlueprint::fromArray($blueprint);
        self::assertSame(FieldProtection::InternalOnly, $contract->fields[5]->protection);
        self::assertFalse($contract->fields[5]->protection->exposesOutsideInternalMcp());
    }

    public function testEmptyOptionalAnnotationsFollowSchema(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 5);
        $field['semantic'] = '';
        $field['comment'] = '';
        $fields[5] = $field;
        $blueprint['fields'] = $fields;

        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testSensitiveFieldCannotBeReadableOrAggregateOnly(): void
    {
        foreach (['readable', 'aggregate_only'] as $protection) {
            $blueprint = self::exampleBlueprint();
            $fields = self::arrayAt($blueprint, 'fields');
            $field = self::objectAt($fields, 5);
            $field['field_id'] = 'fld_device_repair_access_token';
            $field['name'] = 'access_token';
            $field['protection'] = $protection;
            $field['semantic'] = 'token';
            $fields[5] = $field;
            $blueprint['fields'] = $fields;

            $codes = $this->errorCodes($blueprint);

            self::assertContains('sensitive_field_overexposed', $codes, $protection);
        }
    }

    public function testMalformedAndDuplicateTombstonesAreRejected(): void
    {
        $blueprint = self::exampleBlueprint();
        $tombstones = self::arrayAt($blueprint, 'tombstones');
        $tombstone = self::objectAt($tombstones, 0);
        $tombstone['field_id'] = 'legacy_contact';
        $tombstone['name'] = 'LegacyContact';
        $tombstones[0] = $tombstone;
        $blueprint['tombstones'] = $tombstones;

        $errors = $this->validator->validate($blueprint);
        self::assertTrue(self::hasErrorAt($errors, '$.tombstones[0].field_id'));
        self::assertTrue(self::hasErrorAt($errors, '$.tombstones[0].name'));

        $blueprint = self::exampleBlueprint();
        $tombstones = self::arrayAt($blueprint, 'tombstones');
        $tombstones[] = self::objectAt($tombstones, 0);
        $blueprint['tombstones'] = $tombstones;

        self::assertContains('duplicate_tombstone_field_id', $this->errorCodes($blueprint));
        try {
            ModuleBlueprint::fromArray($blueprint);
            self::fail('重复墓碑不应进入 DTO');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('重复墓碑', $exception->getMessage());
        }
    }

    public function testTombstoneFieldIdAndNameCannotBeReused(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 5);
        $field['field_id'] = 'fld_device_repair_legacy_contact';
        $field['name'] = 'legacy_contact';
        $fields[5] = $field;
        $blueprint['fields'] = $fields;

        $codes = $this->errorCodes($blueprint);

        self::assertContains('tombstone_field_id_reused', $codes);
        self::assertContains('tombstone_field_name_reused', $codes);
    }

    public function testSensitiveMetricCannotEnableFreeSlicing(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['free_slice_enabled'] = true;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        self::assertContains('sensitive_metric_free_slice', $this->errorCodes($blueprint));
    }

    public function testDuplicateSuppressionFieldsAreRejected(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['complementary_suppression_fields'] = ['reporter_id', 'reporter_id'];
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        self::assertContains('duplicate_suppression_field', $this->errorCodes($blueprint));
    }

    public function testMetricReferencesMustPointToDeclaredFields(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['protection_subject'] = 'missing_subject';
        $metric['complementary_suppression_fields'] = ['missing_field'];
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        $codes = $this->errorCodes($blueprint);

        self::assertContains('unknown_protection_subject', $codes);
        self::assertContains('unknown_suppression_field', $codes);
    }

    public function testWholeNumberContributionLimitFollowsJsonSchemaInteger(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['contribution_limit'] = 1.0;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        self::assertSame([], $this->errorCodes($blueprint));
        $contract = ModuleBlueprint::fromArray($blueprint);
        self::assertSame(1, $contract->fixedMetrics[0]->contributionLimit);

        $metric['contribution_limit'] = 1.5;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;
        self::assertContains('invalid_type', $this->errorCodes($blueprint));
    }

    public function testUnsupportedTypeIsRejected(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 0);
        $field['type'] = 'vector';
        $fields[0] = $field;
        $blueprint['fields'] = $fields;

        self::assertContains('unsupported_type', $this->errorCodes($blueprint));
    }

    public function testDualDatabaseTypeMapIsFrozenAndComplete(): void
    {
        $expected = [
            'string' => ['varchar(255)', 'varchar(255)'],
            'text' => ['text', 'text'],
            'integer' => ['integer', 'int'],
            'bigint' => ['bigint', 'bigint'],
            'boolean' => ['boolean', 'tinyint(1)'],
            'decimal' => ['numeric(18,2)', 'decimal(18,2)'],
            'date' => ['date', 'date'],
            'datetime' => ['timestamptz', 'datetime(6)'],
            'json' => ['jsonb', 'json'],
            'uuid' => ['uuid', 'char(36)'],
            'binary' => ['bytea', 'blob'],
        ];

        foreach ($expected as $logicalType => [$postgresql, $mysql]) {
            self::assertTrue(DatabaseTypeMap::supports($logicalType));
            self::assertSame($postgresql, DatabaseTypeMap::columnType($logicalType, DatabaseTypeMap::POSTGRESQL));
            self::assertSame($mysql, DatabaseTypeMap::columnType($logicalType, DatabaseTypeMap::MYSQL));
        }
        self::assertFalse(DatabaseTypeMap::supports('geometry'));
    }

    public function testStructuredErrorContainsActionableFix(): void
    {
        $errors = $this->validator->validate(['module_id' => 'broken']);
        self::assertNotEmpty($errors);
        foreach ($errors as $error) {
            self::assertNotSame('', $error->code);
            self::assertStringStartsWith('$', $error->jsonPath);
            self::assertNotSame('', $error->reason);
            self::assertNotSame('', $error->suggestedFix);
        }
    }

    public function testExplicitNullsDoNotCountAsSafeDefaults(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 0);
        $field['required'] = null;
        $fields[0] = $field;
        $blueprint['fields'] = $fields;
        self::assertTrue(self::hasErrorAt($this->validator->validate($blueprint), '$.fields[0].required'));

        $blueprint = self::exampleBlueprint();
        $blueprint['tombstones'] = null;
        self::assertTrue(self::hasErrorAt($this->validator->validate($blueprint), '$.tombstones'));

        $blueprint = self::exampleBlueprint();
        $blueprint['fixed_metrics'] = null;
        self::assertTrue(self::hasErrorAt($this->validator->validate($blueprint), '$.fixed_metrics'));

        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['free_slice_enabled'] = null;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;
        self::assertTrue(self::hasErrorAt(
            $this->validator->validate($blueprint),
            '$.fixed_metrics[0].free_slice_enabled',
        ));
    }

    public function testJsonObjectsAreNotAcceptedAsLists(): void
    {
        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $blueprint['fields'] = (object) ['0' => (object) self::objectAt($fields, 0)];
        $json = json_encode($blueprint);
        self::assertIsString($json);
        self::assertTrue(self::hasErrorAt($this->validator->validateJson($json), '$.fields'));

        $blueprint = self::exampleBlueprint();
        $blueprint['tombstones'] = (object) [];
        $json = json_encode($blueprint);
        self::assertIsString($json);
        self::assertTrue(self::hasErrorAt($this->validator->validateJson($json), '$.tombstones'));

        $blueprint = self::exampleBlueprint();
        $blueprint['fixed_metrics'] = (object) [];
        $json = json_encode($blueprint);
        self::assertIsString($json);
        self::assertTrue(self::hasErrorAt($this->validator->validateJson($json), '$.fixed_metrics'));
    }

    public function testSchemaFileIsFrozenJsonAndEmptyObjectGetsFieldErrors(): void
    {
        $schemaJson = file_get_contents(ContractSchema::schemaPath());
        self::assertIsString($schemaJson);
        $schema = json_decode($schemaJson, true);
        self::assertIsArray($schema);
        self::assertSame(false, $schema['additionalProperties'] ?? null);

        $errors = $this->validator->validateJson('{}');
        self::assertNotSame([], $errors);
        self::assertNotContains('invalid_json_document', array_map(
            static fn ($error): string => $error->code,
            $errors,
        ));
        self::assertContains('missing_required_property', array_map(
            static fn ($error): string => $error->code,
            $errors,
        ));
    }

    /** @return array<string, mixed> */
    private static function exampleBlueprint(): array
    {
        $path = dirname(__DIR__, 4) . '/app/Mcp/Contract/Examples/device-repair.blueprint.json';
        $json = file_get_contents($path);
        if (!is_string($json)) {
            throw new LogicException('无法读取标杆契约样例');
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new LogicException('标杆契约样例必须是 JSON 对象');
        }

        return self::stringKeyedArray($decoded);
    }

    /**
     * @param list<ValidationError> $errors
     */
    private static function hasErrorAt(array $errors, string $path): bool
    {
        foreach ($errors as $error) {
            if ($error->jsonPath === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $blueprint
     * @return list<string>
     */
    private function errorCodes(array $blueprint): array
    {
        $codes = [];
        foreach ($this->validator->validate($blueprint) as $error) {
            $codes[] = $error->code;
        }

        return $codes;
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function arrayAt(array $data, int|string $key): array
    {
        $value = $data[$key] ?? null;
        if (!is_array($value)) {
            throw new LogicException('测试夹具缺少数组键');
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
            throw new LogicException('测试夹具缺少对象键');
        }

        return self::stringKeyedArray($value);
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
}
