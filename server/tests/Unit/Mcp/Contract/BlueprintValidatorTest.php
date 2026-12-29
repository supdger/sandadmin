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
        $tombstone = $contract->tombstones['fld_device_repair_legacy_contact'];
        self::assertSame('legacy_contact', $tombstone->originalName);
        self::assertSame('0.9.0', $tombstone->deletedInVersion);
        self::assertSame([
            'field_id' => 'fld_device_repair_legacy_contact',
            'name' => 'legacy_contact',
            'deleted_in' => '0.9.0',
        ], $tombstone->toArray());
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

            self::assertContains('credential_field_must_be_secret_never', $codes, $protection);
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
        self::assertSame(
            '^[a-z][a-z0-9_]{2,62}$',
            self::nestedValue($schema, ['properties', 'tables', 'properties', 'postgresql', 'pattern']),
        );
        self::assertSame(63, self::nestedValue($schema, ['properties', 'tables', 'properties', 'postgresql', 'maxLength']));
        self::assertSame(
            '^[a-z][a-z0-9_]{0,62}$',
            self::nestedValue($schema, ['properties', 'fields', 'items', 'properties', 'name', 'pattern']),
        );
        self::assertSame(63, self::nestedValue($schema, ['properties', 'fields', 'items', 'properties', 'name', 'maxLength']));
        self::assertSame(
            false,
            self::nestedValue($schema, ['properties', 'fixed_metrics', 'items', 'allOf', 0, 'then', 'properties', 'free_slice_enabled', 'const']),
        );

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

    public function testEveryNonSecretProtectionIsRejectedForCredentialFields(): void
    {
        foreach (['masked', 'aggregate_only', 'readable', 'internal_only', null] as $protection) {
            $blueprint = self::exampleBlueprint();
            $fields = self::arrayAt($blueprint, 'fields');
            $field = self::objectAt($fields, 5);
            $field['field_id'] = 'fld_device_repair_access_token';
            $field['name'] = 'access_token';
            $field['semantic'] = 'token';
            if ($protection === null) {
                unset($field['protection']);
            } else {
                $field['protection'] = $protection;
            }
            $fields[5] = $field;
            $blueprint['fields'] = $fields;

            self::assertContains(
                'credential_field_must_be_secret_never',
                $this->errorCodes($blueprint),
                (string) $protection,
            );
        }

        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 5);
        $field['field_id'] = 'fld_device_repair_access_token';
        $field['name'] = 'access_token';
        $field['semantic'] = 'token';
        $field['protection'] = 'secret_never';
        $fields[5] = $field;
        $blueprint['fields'] = $fields;
        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testTrustedCredentialClassificationCoversKeyMaterialFamilies(): void
    {
        foreach (['password_hash', 'client_secret', 'api_key', 'private_key', 'salt_value', 'credential_blob'] as $name) {
            $blueprint = self::exampleBlueprint();
            $fields = self::arrayAt($blueprint, 'fields');
            $field = self::objectAt($fields, 5);
            $field['field_id'] = 'fld_device_repair_' . $name;
            $field['name'] = $name;
            $field['protection'] = 'masked';
            unset($field['semantic'], $field['comment']);
            $fields[5] = $field;
            $blueprint['fields'] = $fields;

            self::assertContains('credential_field_must_be_secret_never', $this->errorCodes($blueprint), $name);
        }
    }

    public function testCredentialClassificationUsesSemanticAndCommentWithoutSubstringNoise(): void
    {
        foreach (['semantic' => 'password', 'comment' => 'stores the access token'] as $key => $value) {
            $blueprint = self::exampleBlueprint();
            $fields = self::arrayAt($blueprint, 'fields');
            $field = self::objectAt($fields, 5);
            $field['field_id'] = 'fld_device_repair_callback_value';
            $field['name'] = 'callback_value';
            $field['protection'] = 'masked';
            unset($field['semantic'], $field['comment']);
            $field[$key] = $value;
            $fields[5] = $field;
            $blueprint['fields'] = $fields;

            self::assertContains('credential_field_must_be_secret_never', $this->errorCodes($blueprint), $key);
        }

        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 5);
        $field['field_id'] = 'fld_device_repair_monkey';
        $field['name'] = 'monkey';
        $field['protection'] = 'masked';
        unset($field['semantic'], $field['comment']);
        $fields[5] = $field;
        $blueprint['fields'] = $fields;
        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testMetricsCannotReferenceSecretNeverFields(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['protection_subject'] = 'callback_token';
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;
        self::assertContains('secret_never_metric_reference', $this->errorCodes($blueprint));

        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['complementary_suppression_fields'] = ['callback_token'];
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;
        self::assertContains('secret_never_metric_reference', $this->errorCodes($blueprint));
    }

    public function testMetricSensitivityIsDerivedFromReferencedFieldProtection(): void
    {
        foreach (['internal_only', 'masked', 'aggregate_only'] as $protection) {
            $blueprint = self::exampleBlueprint();
            $fields = self::arrayAt($blueprint, 'fields');
            $fieldIndex = self::fieldIndex($fields, 'reporter_id');
            $field = self::objectAt($fields, $fieldIndex);
            $field['protection'] = $protection;
            $fields[$fieldIndex] = $field;
            $blueprint['fields'] = $fields;
            $metrics = self::arrayAt($blueprint, 'fixed_metrics');
            $metric = self::objectAt($metrics, 0);
            $metric['sensitive'] = false;
            $metrics[0] = $metric;
            $blueprint['fixed_metrics'] = $metrics;

            self::assertContains('sensitive_metric_underreported', $this->errorCodes($blueprint), $protection);
        }

        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'reporter_id');
        $field = self::objectAt($fields, $fieldIndex);
        $field['protection'] = 'readable';
        $fields[$fieldIndex] = $field;
        $blueprint['fields'] = $fields;
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        foreach ([0, 1] as $metricIndex) {
            $metric = self::objectAt($metrics, $metricIndex);
            $metric['sensitive'] = false;
            $metric['complementary_suppression_fields'] = ['device_id'];
            $metrics[$metricIndex] = $metric;
        }
        $blueprint['fixed_metrics'] = $metrics;
        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testDerivedSensitiveMetricCannotFreeSliceEvenWhenAuthorSaysFalse(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['sensitive'] = false;
        $metric['free_slice_enabled'] = true;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        $codes = $this->errorCodes($blueprint);
        self::assertContains('sensitive_metric_underreported', $codes);
        self::assertContains('sensitive_metric_free_slice', $codes);
    }

    public function testMetricMayUpgradeSensitivityBeyondDerivedLevel(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        foreach ([0, 1] as $metricIndex) {
            $metric = self::objectAt($metrics, $metricIndex);
            $metric['protection_subject'] = 'device_id';
            $metric['complementary_suppression_fields'] = ['device_id'];
            $metric['sensitive'] = true;
            $metrics[$metricIndex] = $metric;
        }
        $blueprint['fixed_metrics'] = $metrics;

        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testRenamePreservingFieldIdPassesCrossVersionEvolution(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'detail');
        $field = self::objectAt($fields, $fieldIndex);
        $field['name'] = 'repair_detail';
        $fields[$fieldIndex] = $field;
        $candidate['fields'] = $fields;

        self::assertSame([], $this->errorCodes($candidate));
        self::assertSame([], $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testRenamePreservingFieldIdAllowsNewFieldToReuseOldName(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'detail');
        $field = self::objectAt($fields, $fieldIndex);
        $field['name'] = 'repair_detail';
        $fields[$fieldIndex] = $field;
        $fields[] = [
            'field_id' => 'fld_device_repair_old_detail',
            'name' => 'detail',
            'type' => 'string',
            'protection' => 'readable',
        ];
        $candidate['fields'] = $fields;

        self::assertSame([], $this->errorCodes($candidate));
        self::assertSame([], $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testDeletionWithCompleteTombstonePassesCrossVersionEvolution(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'detail');
        unset($fields[$fieldIndex]);
        $candidate['fields'] = array_values($fields);
        $tombstones = self::arrayAt($candidate, 'tombstones');
        $tombstones[] = [
            'field_id' => 'fld_device_repair_detail',
            'name' => 'detail',
            'deleted_in' => '1.1.0',
        ];
        $candidate['tombstones'] = $tombstones;

        self::assertSame([], $this->errorCodes($candidate));
        self::assertSame([], $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testDeletionVersionMustBeInsideBaselineToCandidateRange(): void
    {
        $makeCandidate = static function (string $deletedIn): array {
            $candidate = self::exampleBlueprint();
            $candidate['schema_version'] = '1.2.0';
            $fields = self::arrayAt($candidate, 'fields');
            unset($fields[self::fieldIndex($fields, 'detail')]);
            $candidate['fields'] = array_values($fields);
            $tombstones = self::arrayAt($candidate, 'tombstones');
            $tombstones[] = [
                'field_id' => 'fld_device_repair_detail',
                'name' => 'detail',
                'deleted_in' => $deletedIn,
            ];
            $candidate['tombstones'] = $tombstones;

            return $candidate;
        };
        $baseline = self::exampleBlueprint();

        self::assertSame([], $this->evolutionErrorCodes($baseline, $makeCandidate('1.1.0')));
        self::assertContains(
            'published_field_tombstone_version_out_of_range',
            $this->evolutionErrorCodes($baseline, $makeCandidate('1.0.0')),
        );
        self::assertContains(
            'published_field_tombstone_version_out_of_range',
            $this->evolutionErrorCodes($baseline, $makeCandidate('1.2.1')),
        );
    }

    public function testDeletingPublishedFieldWithoutTombstoneIsRejected(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        unset($fields[self::fieldIndex($fields, 'detail')]);
        $candidate['fields'] = array_values($fields);

        self::assertContains('published_field_deleted_without_tombstone', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testClearedOrTamperedHistoricalTombstonesAreRejected(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $candidate['tombstones'] = [];
        self::assertContains('tombstone_history_cleared', $this->evolutionErrorCodes($baseline, $candidate));

        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $tombstones = self::arrayAt($candidate, 'tombstones');
        $tombstone = self::objectAt($tombstones, 0);
        $tombstone['name'] = 'rewritten_contact';
        $tombstones[0] = $tombstone;
        $candidate['tombstones'] = $tombstones;
        self::assertContains('tombstone_history_tampered', $this->evolutionErrorCodes($baseline, $candidate));

        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $tombstones = self::arrayAt($candidate, 'tombstones');
        $tombstone = self::objectAt($tombstones, 0);
        $tombstone['deleted_in'] = '9.9.9';
        $tombstones[0] = $tombstone;
        $candidate['tombstones'] = $tombstones;
        self::assertContains('tombstone_history_tampered', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testChangingPublishedFieldIdIsRejected(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'title');
        $field = self::objectAt($fields, $fieldIndex);
        $field['field_id'] = 'fld_device_repair_title_new';
        $fields[$fieldIndex] = $field;
        $candidate['fields'] = $fields;

        self::assertContains('published_field_id_changed', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testPublishedFieldsCannotSwapFieldIds(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $titleIndex = self::fieldIndex($fields, 'title');
        $detailIndex = self::fieldIndex($fields, 'detail');
        $titleField = self::objectAt($fields, $titleIndex);
        $detailField = self::objectAt($fields, $detailIndex);
        $titleField['field_id'] = 'fld_device_repair_detail';
        $detailField['field_id'] = 'fld_device_repair_title';
        $fields[$titleIndex] = $titleField;
        $fields[$detailIndex] = $detailField;
        $candidate['fields'] = $fields;

        self::assertSame([], $this->errorCodes($candidate));
        self::assertContains('published_field_ids_swapped', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testPublishedAndTombstonedFieldIdsCannotBeReused(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'title');
        $field = self::objectAt($fields, $fieldIndex);
        $field['field_id'] = 'fld_device_repair_reporter_id';
        $fields[$fieldIndex] = $field;
        $candidate['fields'] = $fields;
        self::assertContains('published_field_id_reused', $this->evolutionErrorCodes($baseline, $candidate));

        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'detail');
        $field = self::objectAt($fields, $fieldIndex);
        $field['field_id'] = 'fld_device_repair_legacy_contact';
        $fields[$fieldIndex] = $field;
        $candidate['fields'] = $fields;
        self::assertContains('tombstoned_field_id_reused', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testTableAndColumnIdentifiersAreLimitedToShared63Bytes(): void
    {
        $blueprint = self::exampleBlueprint();
        $blueprint['tables'] = [
            'postgresql' => 't' . str_repeat('a', 62),
            'mysql' => 't' . str_repeat('a', 62),
        ];
        self::assertSame([], $this->errorCodes($blueprint));

        $blueprint['tables'] = [
            'postgresql' => 't' . str_repeat('a', 63),
            'mysql' => 't' . str_repeat('a', 63),
        ];
        self::assertContains('invalid_format', $this->errorCodes($blueprint));

        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'title');
        $field = self::objectAt($fields, $fieldIndex);
        $field['name'] = 'f' . str_repeat('a', 62);
        $fields[$fieldIndex] = $field;
        $blueprint['fields'] = $fields;
        self::assertSame([], $this->errorCodes($blueprint));

        $field['name'] = 'f' . str_repeat('a', 63);
        $fields[$fieldIndex] = $field;
        $blueprint['fields'] = $fields;
        self::assertContains('invalid_format', $this->errorCodes($blueprint));
    }

    public function testPrimaryKeyStrategyAndColumnTypeCombinationsAreStrict(): void
    {
        foreach ([
            'snowflake_bigint' => ['bigint'],
            'uuid' => ['uuid'],
            'auto_increment' => ['integer', 'bigint'],
        ] as $strategy => $validTypes) {
            foreach ($validTypes as $type) {
                $blueprint = self::blueprintWithPrimaryKey($strategy, $type);
                self::assertNotContains('invalid_primary_key_type_combination', $this->errorCodes($blueprint), $strategy . '/' . $type);
            }
        }

        foreach ([
            'snowflake_bigint' => ['integer', 'uuid', 'string'],
            'uuid' => ['bigint', 'string'],
            'auto_increment' => ['uuid', 'string'],
        ] as $strategy => $invalidTypes) {
            foreach ($invalidTypes as $type) {
                $blueprint = self::blueprintWithPrimaryKey($strategy, $type);
                self::assertContains('invalid_primary_key_type_combination', $this->errorCodes($blueprint), $strategy . '/' . $type);
            }
        }
    }

    public function testThreePublishedFieldsCannotRotateNamesAmongSameIds(): void
    {
        $baseline = self::exampleBlueprint();
        $candidate = self::exampleBlueprint();
        $candidate['schema_version'] = '1.1.0';
        $fields = self::arrayAt($candidate, 'fields');
        $rotations = [
            self::fieldIndex($fields, 'title') => 'detail',
            self::fieldIndex($fields, 'detail') => 'status',
            self::fieldIndex($fields, 'status') => 'title',
        ];
        foreach ($rotations as $fieldIndex => $rotatedName) {
            $field = self::objectAt($fields, $fieldIndex);
            $field['name'] = $rotatedName;
            $fields[$fieldIndex] = $field;
        }
        $candidate['fields'] = $fields;

        self::assertSame([], $this->errorCodes($candidate));
        self::assertContains('published_field_ids_swapped', $this->evolutionErrorCodes($baseline, $candidate));
    }

    public function testSecretNeverProtectionIsLockedByFieldIdAcrossRenameAndMetadataRemoval(): void
    {
        foreach (['readable', null] as $downgradedProtection) {
            $baseline = self::exampleBlueprint();
            $candidate = self::exampleBlueprint();
            $candidate['schema_version'] = '1.1.0';
            $fields = self::arrayAt($candidate, 'fields');
            $fieldIndex = self::fieldIndex($fields, 'callback_token');
            $field = self::objectAt($fields, $fieldIndex);
            $field['name'] = 'callback_value';
            unset($field['semantic'], $field['comment']);
            if ($downgradedProtection === null) {
                unset($field['protection']);
            } else {
                $field['protection'] = $downgradedProtection;
            }
            $fields[$fieldIndex] = $field;
            $candidate['fields'] = $fields;
            $metrics = self::arrayAt($candidate, 'fixed_metrics');
            $metric = self::objectAt($metrics, 0);
            $metric['protection_subject'] = 'callback_value';
            $metrics[0] = $metric;
            $candidate['fixed_metrics'] = $metrics;

            self::assertSame([], $this->errorCodes($candidate), (string) $downgradedProtection);
            $codes = $this->evolutionErrorCodes($baseline, $candidate);
            self::assertContains('secret_never_protection_downgraded', $codes, (string) $downgradedProtection);
            self::assertContains('secret_never_metric_reference', $codes, (string) $downgradedProtection);
        }
    }

    public function testDatabaseIdentifiersRejectTrailingNewline(): void
    {
        $blueprint = self::exampleBlueprint();
        $tables = self::objectAt($blueprint, 'tables');
        $tables['mysql'] = 'sand_device_repair_order' . "\n";
        $blueprint['tables'] = $tables;
        self::assertContains('invalid_format', $this->errorCodes($blueprint));

        $blueprint = self::exampleBlueprint();
        $fields = self::arrayAt($blueprint, 'fields');
        $fieldIndex = self::fieldIndex($fields, 'title');
        $field = self::objectAt($fields, $fieldIndex);
        $field['name'] = 'title' . "\n";
        $fields[$fieldIndex] = $field;
        $blueprint['fields'] = $fields;
        self::assertContains('invalid_format', $this->errorCodes($blueprint));

        $blueprint = self::exampleBlueprint();
        $primaryKey = self::objectAt($blueprint, 'primary_key');
        $primaryKey['column'] = 'id' . "\n";
        $blueprint['primary_key'] = $primaryKey;
        self::assertContains('invalid_format', $this->errorCodes($blueprint));
    }

    public function testContributionLimitRejectsNonFiniteAndIntegerOverflow(): void
    {
        foreach ([0, -1, 1.5, NAN, INF, 1.0e20, (float) PHP_INT_MAX] as $contributionLimit) {
            $blueprint = self::exampleBlueprint();
            $metrics = self::arrayAt($blueprint, 'fixed_metrics');
            $metric = self::objectAt($metrics, 0);
            $metric['contribution_limit'] = $contributionLimit;
            $metrics[0] = $metric;
            $blueprint['fixed_metrics'] = $metrics;

            self::assertContains('invalid_type', $this->errorCodes($blueprint), (string) $contributionLimit);
        }

        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['contribution_limit'] = PHP_INT_MAX;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;
        self::assertSame([], $this->errorCodes($blueprint));
    }

    public function testFixedMetricDtoRejectsIntegerOverflowInsteadOfCasting(): void
    {
        $blueprint = self::exampleBlueprint();
        $metrics = self::arrayAt($blueprint, 'fixed_metrics');
        $metric = self::objectAt($metrics, 0);
        $metric['contribution_limit'] = (float) PHP_INT_MAX;
        $metrics[0] = $metric;
        $blueprint['fixed_metrics'] = $metrics;

        $this->expectException(InvalidArgumentException::class);
        ModuleBlueprint::fromArray($blueprint);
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
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $candidate
     * @return list<string>
     */
    private function evolutionErrorCodes(array $baseline, array $candidate): array
    {
        $codes = [];
        foreach ($this->validator->validateEvolution($baseline, $candidate) as $error) {
            $codes[] = $error->code;
        }

        return $codes;
    }

    /**
     * @param array<mixed> $fields
     */
    private static function fieldIndex(array $fields, string $name): int
    {
        foreach ($fields as $index => $field) {
            if (is_array($field) && ($field['name'] ?? null) === $name) {
                return (int) $index;
            }
        }

        throw new LogicException('测试夹具缺少字段：' . $name);
    }

    /** @return array<string, mixed> */
    private static function blueprintWithPrimaryKey(string $strategy, string $type): array
    {
        $blueprint = self::exampleBlueprint();
        $primaryKey = self::objectAt($blueprint, 'primary_key');
        $primaryKey['strategy'] = $strategy;
        $blueprint['primary_key'] = $primaryKey;
        $fields = self::arrayAt($blueprint, 'fields');
        $field = self::objectAt($fields, 0);
        $field['type'] = $type;
        $fields[0] = $field;
        $blueprint['fields'] = $fields;

        return $blueprint;
    }

    /**
     * @param array<mixed> $data
     * @param list<int|string> $keys
     */
    private static function nestedValue(array $data, array $keys): mixed
    {
        $value = $data;
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                throw new LogicException('测试夹具缺少嵌套键');
            }
            $value = $value[$key];
        }

        return $value;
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
