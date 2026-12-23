<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

use stdClass;

use function array_key_exists;
use function array_keys;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function strtolower;

/** 纯 PHP 确定性模块蓝图校验器，零大模型依赖。 */
final class BlueprintValidator
{
    /** @var list<string> */
    private const MODULE_KEYS = [
        'module_id',
        'schema_version',
        'name',
        'permissions_prefix',
        'menu_path',
        'tables',
        'primary_key',
        'fields',
        'tombstones',
        'fixed_metrics',
        'write_tier',
        'production_enabled',
    ];

    /** @var list<string> */
    private const FIELD_KEYS = [
        'field_id',
        'name',
        'type',
        'protection',
        'required',
        'semantic',
        'comment',
    ];

    /** @var list<string> */
    private const TOMBSTONE_KEYS = ['field_id', 'name', 'deleted_in'];

    /** @var list<string> */
    private const METRIC_KEYS = [
        'metric_id',
        'name',
        'subject',
        'protection_subject',
        'contribution_limit',
        'complementary_suppression_fields',
        'sensitive',
        'free_slice_enabled',
    ];

    /** PostgreSQL 15/17 与 MySQL 8.4 共享标识符上限：ASCII 蛇形下单字符即单字节。 */
    private const DATABASE_IDENTIFIER_PATTERN = '/\A[a-z][a-z0-9_]{0,62}\z/';
    private const TABLE_IDENTIFIER_PATTERN = '/\A[a-z][a-z0-9_]{2,62}\z/';

    /** float 无法精确表示 PHP_INT_MAX；2^63 是唯一安全的右开边界。 */
    private const INT64_EXCLUSIVE_FLOAT_BOUND = 9223372036854775808.0;

    /** @var array<string, list<string>> */
    private const PRIMARY_KEY_TYPE_RULES = [
        'auto_increment' => ['integer', 'bigint'],
        'snowflake_bigint' => ['bigint'],
        'uuid' => ['uuid'],
    ];

    /** @var list<string> */
    private const CREDENTIAL_WORDS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'private_key',
        'api_key',
        'access_key',
        'auth_key',
        'encryption_key',
        'client_secret',
        'salt',
        'credential',
        'credentials',
        'passwords',
        'secrets',
        'tokens',
        'private_keys',
        'api_keys',
        'access_keys',
        'auth_keys',
        'encryption_keys',
        'client_secrets',
        'salts',
    ];

    /** @var list<string> */
    private const CREDENTIAL_WORDS_ZH = ['密码', '密钥', '令牌', '私钥', '盐值', '凭据'];

    /** @return list<ValidationError> */
    public function validateJson(string $json): array
    {
        $trimmed = trim($json);
        $decoded = json_decode($trimmed);
        if (!$decoded instanceof stdClass) {
            return [new ValidationError(
                'invalid_json_document',
                '$',
                '蓝图必须是合法 JSON 对象。',
                '修正 JSON 语法，并确保顶层是对象而不是数组或标量。',
            )];
        }

        $document = json_decode($trimmed, true);
        if (!is_array($document)) {
            return [new ValidationError(
                'invalid_json_document',
                '$',
                '蓝图必须是合法 JSON 对象。',
                '修正 JSON 语法，并确保顶层是对象而不是数组或标量。',
            )];
        }

        return array_merge(
            $this->jsonShapeErrors($decoded),
            $this->validate(self::stringKeyedArray($document)),
        );
    }

    /**
     * JSON 关联解码会把顺序数字键对象抹成数组；这里在原始对象树上补回数组位置检查。
     *
     * @return list<ValidationError>
     */
    private function jsonShapeErrors(stdClass $root): array
    {
        $errors = [];
        $properties = get_object_vars($root);
        foreach (['fields', 'tombstones', 'fixed_metrics'] as $key) {
            $value = $properties[$key] ?? null;
            if ($value instanceof stdClass) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    '$.' . $key,
                    $key . ' 必须是 JSON 数组，不能是对象。',
                    '把该属性改成 [] 包裹的数组；空数组写 []，不是 {}。',
                );
            }
        }

        $metrics = $root->fixed_metrics ?? null;
        if (is_array($metrics)) {
            foreach ($metrics as $index => $metric) {
                if (!$metric instanceof stdClass) {
                    continue;
                }
                $suppression = $metric->complementary_suppression_fields ?? null;
                if ($suppression instanceof stdClass) {
                    $errors[] = new ValidationError(
                        'invalid_type',
                        '$.fixed_metrics[' . $index . '].complementary_suppression_fields',
                        'complementary_suppression_fields 必须是 JSON 数组，不能是对象。',
                        '把字段名放进 [] 数组；空数组写 []，不是 {}。',
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $document
     * @return list<ValidationError>
     */
    public function validate(array $document): array
    {
        $errors = [];
        $this->rejectUnknown($document, self::MODULE_KEYS, '$', $errors);
        $this->requireKeys($document, [
            'module_id',
            'schema_version',
            'name',
            'permissions_prefix',
            'menu_path',
            'tables',
            'primary_key',
            'fields',
            'write_tier',
            'production_enabled',
        ], '$', $errors);

        $this->validateNonEmptyString($document, 'name', '$', $errors);
        $this->validatePattern(
            $document,
            'module_id',
            '/\A[a-z][a-z0-9_]{1,63}\z/',
            '$',
            'module_id 必须是小写蛇形稳定标识。',
            '使用小写字母、数字和下划线，例如 device_repair；发布后不要修改。',
            $errors,
        );
        $this->validatePattern(
            $document,
            'schema_version',
            '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)\z/',
            '$',
            'schema_version 必须是语义版本。',
            '改成 MAJOR.MINOR.PATCH 形式，例如 1.0.0。',
            $errors,
        );
        $this->validatePattern(
            $document,
            'permissions_prefix',
            '/\A[a-z][a-z0-9_]*(?::[a-z][a-z0-9_]*)+\z/',
            '$',
            'permissions_prefix 必须符合 <域>:<资源> 权限码前缀规范。',
            '使用小写权限码前缀，例如 asset:device_repair。',
            $errors,
        );
        $this->validatePattern(
            $document,
            'menu_path',
            '#\A/[a-z0-9][a-z0-9/_-]*[a-z0-9]\z#',
            '$',
            'menu_path 必须是以 / 开头的小写菜单路径。',
            '使用小写路径段，例如 /asset/device-repair。',
            $errors,
        );

        $fieldDefinitions = $this->validateFields($document, $errors);
        $fieldNames = array_keys($fieldDefinitions);
        $this->validateTables($document, $errors);
        $this->validatePrimaryKey($document, $fieldDefinitions, $errors);
        $this->validateTombstones($document, $fieldNames, $errors);
        $this->validateFixedMetrics($document, $fieldDefinitions, $errors);
        $this->validateWriteTierProduction($document, $errors);

        return $errors;
    }

    /**
     * 以已发布基线契约为参照校验跨版本演进；本方法只输出演进错误，单份契约错误仍由 validate() 负责。
     *
     * @param array<string, mixed> $baselineDocument 已发布基线契约
     * @param array<string, mixed> $candidateDocument 待注册新版契约
     * @return list<ValidationError>
     */
    public function validateEvolution(array $baselineDocument, array $candidateDocument): array
    {
        $errors = [];
        $baselineModule = self::stringValue($baselineDocument, 'module_id');
        $candidateModule = self::stringValue($candidateDocument, 'module_id');
        if ($baselineModule !== null && $candidateModule !== null && $baselineModule !== $candidateModule) {
            $errors[] = new ValidationError(
                'module_id_mismatch',
                '$.module_id',
                '跨版本演进校验的基线和新版必须是同一个 module_id。',
                '不要借新版契约替换另一个模块；先确认传入的已发布基线是否正确。',
            );
        }

        $baselineVersion = self::stringValue($baselineDocument, 'schema_version');
        $candidateVersion = self::stringValue($candidateDocument, 'schema_version');
        $versionsComparable = self::isContractVersion($baselineVersion) && self::isContractVersion($candidateVersion);
        if (
            $versionsComparable
            && $baselineVersion !== null
            && $candidateVersion !== null
            && version_compare($candidateVersion, $baselineVersion, '<=')
        ) {
            $errors[] = new ValidationError(
                'schema_version_not_advanced',
                '$.schema_version',
                '新版契约版本必须严格大于权威已发布基线版本。',
                '递增 schema_version；不能用旧版本或同版本覆盖已登记历史。',
            );
        }
        $baselineFields = self::activeFieldsById($baselineDocument);
        $candidateFields = self::activeFieldsById($candidateDocument);
        $baselineTombstones = self::tombstonesById($baselineDocument);
        $candidateTombstones = self::tombstonesById($candidateDocument);
        $baselineByName = self::activeFieldsByName($baselineDocument);
        $fieldsByName = self::activeFieldsByName($candidateDocument);

        foreach ($baselineTombstones as $fieldId => $baselineTombstone) {
            $candidateTombstone = $candidateTombstones[$fieldId] ?? null;
            if ($candidateTombstone === null) {
                $errors[] = new ValidationError(
                    'tombstone_history_cleared',
                    '$.tombstones',
                    '历史删除墓碑不允许在新版契约中清除。',
                    '恢复基线契约中的完整墓碑记录；墓碑是永久授权边界。',
                );
                continue;
            }
            if (
                $candidateTombstone['name'] !== $baselineTombstone['name']
                || $candidateTombstone['deleted_in'] !== $baselineTombstone['deleted_in']
            ) {
                $errors[] = new ValidationError(
                    'tombstone_history_tampered',
                    '$.tombstones',
                    '历史删除墓碑的原字段名或删除版本被篡改。',
                    '逐字保留基线墓碑的 field_id、name 和 deleted_in；不要改写历史记录。',
                );
            }
        }

        /** @var array<string, true> $lockedSecretNeverFieldIds */
        $lockedSecretNeverFieldIds = [];
        $fieldIdentityRotationReported = false;
        foreach ($baselineFields as $fieldId => $baselineField) {
            $sameIdField = $candidateFields[$fieldId] ?? null;
            if ($sameIdField !== null) {
                if ($baselineField['protection'] === FieldProtection::SecretNever->value) {
                    $lockedSecretNeverFieldIds[$fieldId] = true;
                    if ($sameIdField['protection'] !== FieldProtection::SecretNever->value) {
                        $errors[] = new ValidationError(
                            'secret_never_protection_downgraded',
                            '$.fields',
                            '已发布 secret_never 字段的保护级别永久不可降级。',
                            '保留该 field_id 的 protection 为 secret_never；改名、删注释或改元数据都不能解除锁定。',
                        );
                    }
                }
                $otherBaselineField = $baselineByName[$sameIdField['name']] ?? null;
                if (
                    !$fieldIdentityRotationReported
                    && $otherBaselineField !== null
                    && $otherBaselineField['field_id'] !== $fieldId
                ) {
                    $fieldIdentityRotationReported = true;
                    $errors[] = new ValidationError(
                        'published_field_ids_swapped',
                        '$.fields',
                        '已发布字段不允许互换、轮换或沿链条接管其他字段的原字段名。',
                        '让每个 field_id 继续指向原字段；多个字段同时改名时也不能互用其他已发布字段的原名称。',
                    );
                }
                continue;
            }
            $sameNameField = $fieldsByName[$baselineField['name']] ?? null;
            if ($sameNameField !== null && $sameNameField['field_id'] !== $fieldId) {
                $errors[] = new ValidationError(
                    'published_field_id_changed',
                    '$.fields',
                    '已发布字段不允许改换 field_id。',
                    '字段改名必须保留原 field_id；确需更换标识时只能删除旧字段并写墓碑，再分配全新 field_id。',
                );
                $replacementId = $sameNameField['field_id'];
                if (isset($baselineFields[$replacementId])) {
                    $errors[] = new ValidationError(
                        'published_field_id_reused',
                        '$.fields',
                        '新版字段占用了另一个已发布字段的 field_id。',
                        '为真正新增的字段分配从未发布、也从未墓碑化的全新 field_id。',
                    );
                }
            }

            if ($sameNameField !== null) {
                continue;
            }
            $deletionTombstone = $candidateTombstones[$fieldId] ?? null;
            if ($deletionTombstone === null) {
                $errors[] = new ValidationError(
                    'published_field_deleted_without_tombstone',
                    '$.tombstones',
                    '删除已发布字段时必须写入完整墓碑。',
                    '在 tombstones 中补记原 field_id、原字段名 name 和删除版本 deleted_in。',
                );
                continue;
            }
            if ($deletionTombstone['name'] !== $baselineField['name']) {
                $errors[] = new ValidationError(
                    'published_field_tombstone_mismatch',
                    '$.tombstones',
                    '删除墓碑中的原字段名与已发布基线不一致。',
                    '把墓碑 name 改成基线中该 field_id 的真实原字段名。',
                );
            }
            if (
                $versionsComparable
                && $baselineVersion !== null
                && $candidateVersion !== null
                && (
                    version_compare($deletionTombstone['deleted_in'], $baselineVersion, '<=')
                    || version_compare($deletionTombstone['deleted_in'], $candidateVersion, '>')
                )
            ) {
                $errors[] = new ValidationError(
                    'published_field_tombstone_version_out_of_range',
                    '$.tombstones',
                    '删除版本必须晚于已发布基线，且不能晚于当前新版契约。',
                    '把 deleted_in 改成字段实际删除时发布的契约版本；通常就是当前 schema_version。',
                );
            }
        }

        foreach ($candidateFields as $fieldId => $candidateField) {
            if (isset($baselineTombstones[$fieldId])) {
                $errors[] = new ValidationError(
                    'tombstoned_field_id_reused',
                    '$.fields',
                    '已墓碑化的 field_id 永久禁止重新启用。',
                    '给新字段分配全新的 field_id；不能回收已删除字段的历史标识。',
                );
            }
        }

        self::validateLockedSecretMetricReferences($candidateDocument, $candidateFields, $lockedSecretNeverFieldIds, $errors);

        return $errors;
    }

    /**
     * @param array<string, mixed> $baselineDocument
     * @param array<string, mixed> $candidateDocument
     * @return list<ValidationError>
     */
    public function validateAgainstPublishedBaseline(array $baselineDocument, array $candidateDocument): array
    {
        return $this->validateEvolution($baselineDocument, $candidateDocument);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $allowedKeys
     * @param list<ValidationError> $errors
     */
    private function rejectUnknown(array $data, array $allowedKeys, string $path, array &$errors): void
    {
        foreach (array_keys($data) as $key) {
            $key = (string) $key;
            if (!in_array($key, $allowedKeys, true)) {
                $errors[] = new ValidationError(
                    'unknown_property',
                    $path . '.' . $key,
                    '契约严格拒绝未知属性，拼写错误不能被静默忽略。',
                    '删除该属性，或改成 Schema 中已冻结的合法属性名。',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     * @param list<ValidationError> $errors
     */
    private function requireKeys(array $data, array $keys, string $path, array &$errors): void
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $data)) {
                $errors[] = new ValidationError(
                    'missing_required_property',
                    $path . '.' . $key,
                    '缺少必填契约属性 ' . $key . '。',
                    '补上该属性；不要靠校验器猜测默认值。',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<ValidationError> $errors
     */
    private function validatePattern(
        array $data,
        string $key,
        string $pattern,
        string $path,
        string $reason,
        string $fix,
        array &$errors,
    ): void {
        if (!array_key_exists($key, $data)) {
            return;
        }
        $value = $data[$key];
        if (!is_string($value)) {
            $errors[] = new ValidationError(
                'invalid_type',
                $path . '.' . $key,
                $key . ' 必须是字符串。',
                '把该属性改成 JSON 字符串。',
            );
            return;
        }
        if ($value === '' || preg_match($pattern, $value) !== 1) {
            $errors[] = new ValidationError('invalid_format', $path . '.' . $key, $reason, $fix);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<ValidationError> $errors
     */
    private function validateNonEmptyString(array $data, string $key, string $path, array &$errors): void
    {
        if (!array_key_exists($key, $data)) {
            return;
        }
        $value = $data[$key];
        if (!is_string($value)) {
            $errors[] = new ValidationError(
                'invalid_type',
                $path . '.' . $key,
                $key . ' 必须是字符串。',
                '把该属性改成 JSON 字符串。',
            );
            return;
        }
        if ($value === '') {
            $errors[] = new ValidationError(
                'invalid_format',
                $path . '.' . $key,
                $key . ' 不能为空。',
                '填写有明确含义的非空字符串。',
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<ValidationError> $errors
     */
    private function validateString(array $data, string $key, string $path, array &$errors): void
    {
        if (!array_key_exists($key, $data)) {
            return;
        }
        if (!is_string($data[$key])) {
            $errors[] = new ValidationError(
                'invalid_type',
                $path . '.' . $key,
                $key . ' 必须是字符串。',
                '把该属性改成 JSON 字符串，或删除该属性。',
            );
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<ValidationError> $errors
     * @return array<string, array{type:?string,protection:string}> 已声明字段；键为字段名，仅用于交叉校验。
     */
    private function validateFields(array $document, array &$errors): array
    {
        $rawFields = $document['fields'] ?? null;
        if (!is_array($rawFields)) {
            if (array_key_exists('fields', $document)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    '$.fields',
                    'fields 必须是字段对象数组。',
                    '把 fields 改成数组，每一项是一个字段对象。',
                );
            }

            return [];
        }

        if (!array_is_list($rawFields)) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.fields',
                'fields 必须是按顺序排列的字段对象数组。',
                '把 fields 改成 JSON 数组，不要写成对象。',
            );

            return [];
        }

        $fieldDefinitions = [];
        $fieldIds = [];
        foreach ($rawFields as $index => $field) {
            $path = '$.fields[' . $index . ']';
            if (!is_array($field)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path,
                    '字段契约必须是对象。',
                    '把这一项改成包含 field_id、name、type 的对象。',
                );
                continue;
            }
            $field = self::stringKeyedArray($field);
            $this->rejectUnknown($field, self::FIELD_KEYS, $path, $errors);
            $this->requireKeys($field, ['field_id', 'name', 'type'], $path, $errors);
            foreach (['field_id', 'name', 'type', 'protection'] as $stringKey) {
                $this->validateNonEmptyString($field, $stringKey, $path, $errors);
            }
            foreach (['semantic', 'comment'] as $stringKey) {
                $this->validateString($field, $stringKey, $path, $errors);
            }

            $fieldId = self::stringValue($field, 'field_id');
            if ($fieldId !== null) {
                if (preg_match('/\Afld_[a-z][a-z0-9_]{2,63}\z/', $fieldId) !== 1) {
                    $errors[] = new ValidationError(
                        'invalid_format',
                        $path . '.field_id',
                        'field_id 必须是 fld_ 开头的稳定小写蛇形标识。',
                        '改成 fld_<含义> 形式；发布后不要复用或修改。',
                    );
                }
                if (isset($fieldIds[$fieldId])) {
                    $errors[] = new ValidationError(
                        'duplicate_field_id',
                        $path . '.field_id',
                        '同一个 field_id 被重复声明。',
                        '为新字段分配全新的稳定 field_id。',
                    );
                }
                $fieldIds[$fieldId] = true;
            }

            $name = self::stringValue($field, 'name');
            if ($name !== null) {
                if (!self::isDatabaseIdentifier($name, self::DATABASE_IDENTIFIER_PATTERN)) {
                    $errors[] = new ValidationError(
                        'invalid_format',
                        $path . '.name',
                        '字段名必须是 63 字节以内的小写蛇形列名。',
                        '改成小写字母、数字和下划线组成的列名；双库共享上限是 63 字节。',
                    );
                }
                if (isset($fieldDefinitions[$name])) {
                    $errors[] = new ValidationError(
                        'duplicate_field_name',
                        $path . '.name',
                        '同一个字段名被重复声明。',
                        '删除重复字段，或给新列使用唯一列名。',
                    );
                }
            }

            $type = self::stringValue($field, 'type');
            if ($type !== null && !DatabaseTypeMap::supports($type)) {
                $errors[] = new ValidationError(
                    'unsupported_type',
                    $path . '.type',
                    '字段类型不在 PostgreSQL/MySQL 双库映射表内。',
                    '改用受支持逻辑类型之一：' . implode(', ', DatabaseTypeMap::logicalTypes()) . '。',
                );
            }

            $protection = self::stringValue($field, 'protection') ?? FieldProtection::default()->value;
            $validProtection = self::isProtection($protection);
            if (!$validProtection) {
                $errors[] = new ValidationError(
                    'invalid_enum',
                    $path . '.protection',
                    'protection 必须是五级保护偏序中的合法值。',
                    '使用 secret_never、internal_only、masked、aggregate_only 或 readable；不填时默认 internal_only。',
                );
            } elseif (self::hasCredentialSemantic($field) && $protection !== FieldProtection::SecretNever->value) {
                $errors[] = new ValidationError(
                    'credential_field_must_be_secret_never',
                    $path . '.protection',
                    '凭据、密钥、密码、令牌、私钥或盐值类字段必须永久禁止外放。',
                    '把 protection 改成 secret_never；masked、aggregate_only、readable 和 internal_only 都不允许。',
                );
            }

            if (array_key_exists('required', $field) && !is_bool($field['required'])) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path . '.required',
                    'required 必须是布尔值。',
                    '改成 true 或 false，或删除该属性。',
                );
            }

            if ($name !== null && !isset($fieldDefinitions[$name])) {
                $fieldDefinitions[$name] = [
                    'type' => $type,
                    'protection' => $validProtection ? $protection : FieldProtection::default()->value,
                ];
            }
        }

        return $fieldDefinitions;
    }

    /**
     * @param array<string, mixed> $document
     * @param list<ValidationError> $errors
     */
    private function validateTables(array $document, array &$errors): void
    {
        $tables = $document['tables'] ?? null;
        if (!is_array($tables)) {
            if (array_key_exists('tables', $document)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    '$.tables',
                    'tables 必须是双库表名对象。',
                    '使用 {"postgresql":"...","mysql":"..."} 形状。',
                );
            }

            return;
        }
        $tables = self::stringKeyedArray($tables);
        $this->rejectUnknown($tables, ['postgresql', 'mysql'], '$.tables', $errors);
        $this->requireKeys($tables, ['postgresql', 'mysql'], '$.tables', $errors);
        foreach (['postgresql', 'mysql'] as $platform) {
            $this->validateNonEmptyString($tables, $platform, '$.tables', $errors);
            $table = self::stringValue($tables, $platform);
            if ($table !== null && !self::isDatabaseIdentifier($table, self::TABLE_IDENTIFIER_PATTERN)) {
                $errors[] = new ValidationError(
                    'invalid_format',
                    '$.tables.' . $platform,
                    $platform . ' 表名必须是 63 字节以内的小写蛇形。',
                    '使用小写字母、数字和下划线组成的表名；PostgreSQL 与 MySQL 共享上限是 63 字节。',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, array{type:?string,protection:string}> $fieldDefinitions
     * @param list<ValidationError> $errors
     */
    private function validatePrimaryKey(array $document, array $fieldDefinitions, array &$errors): void
    {
        $primaryKey = $document['primary_key'] ?? null;
        if (!is_array($primaryKey)) {
            if (array_key_exists('primary_key', $document)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    '$.primary_key',
                    'primary_key 必须是对象。',
                    '使用 {"column":"id","strategy":"snowflake_bigint"} 形状。',
                );
            }

            return;
        }
        $primaryKey = self::stringKeyedArray($primaryKey);
        $this->rejectUnknown($primaryKey, ['column', 'strategy'], '$.primary_key', $errors);
        $this->requireKeys($primaryKey, ['column', 'strategy'], '$.primary_key', $errors);
        foreach (['column', 'strategy'] as $stringKey) {
            $this->validateNonEmptyString($primaryKey, $stringKey, '$.primary_key', $errors);
        }
        $column = self::stringValue($primaryKey, 'column');
        if ($column !== null && !self::isDatabaseIdentifier($column, self::DATABASE_IDENTIFIER_PATTERN)) {
            $errors[] = new ValidationError(
                'invalid_format',
                '$.primary_key.column',
                '主键列名必须是 63 字节以内的小写蛇形列名。',
                '改成小写字母、数字和下划线组成的列名；双库共享上限是 63 字节。',
            );
        }
        if ($column !== null && !array_key_exists($column, $fieldDefinitions)) {
            $errors[] = new ValidationError(
                'unknown_primary_key_column',
                '$.primary_key.column',
                '主键列必须同时出现在 fields 中。',
                '在 fields 中补声明该主键列，或把 primary_key.column 改成已有字段名。',
            );
        }
        $strategy = self::stringValue($primaryKey, 'strategy');
        $allowedTypes = $strategy !== null ? (self::PRIMARY_KEY_TYPE_RULES[$strategy] ?? null) : null;
        if ($strategy !== null && $allowedTypes === null) {
            $errors[] = new ValidationError(
                'invalid_enum',
                '$.primary_key.strategy',
                '主键策略不在冻结清单内。',
                '使用 auto_increment、snowflake_bigint 或 uuid。',
            );
        }
        if ($column !== null && $allowedTypes !== null && isset($fieldDefinitions[$column])) {
            $columnType = $fieldDefinitions[$column]['type'];
            if ($columnType !== null && DatabaseTypeMap::supports($columnType) && !in_array($columnType, $allowedTypes, true)) {
                $errors[] = new ValidationError(
                    'invalid_primary_key_type_combination',
                    '$.primary_key.strategy',
                    '主键策略与主键列类型组合不合法。',
                    'snowflake_bigint 必须使用 bigint，uuid 必须使用 uuid，auto_increment 必须使用 integer 或 bigint。',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $fieldNames
     * @param list<ValidationError> $errors
     */
    private function validateTombstones(array $document, array $fieldNames, array &$errors): void
    {
        $tombstones = array_key_exists('tombstones', $document) ? $document['tombstones'] : [];
        if (!is_array($tombstones)) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.tombstones',
                'tombstones 必须是数组。',
                '删除字段时把旧 field_id、字段名和删除版本写进 tombstones 数组。',
            );

            return;
        }

        if (!array_is_list($tombstones)) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.tombstones',
                'tombstones 必须是按顺序排列的墓碑对象数组。',
                '把 tombstones 改成 JSON 数组，不要写成对象。',
            );

            return;
        }

        $rawFields = $document['fields'] ?? [];
        $activeIds = [];
        if (is_array($rawFields)) {
            foreach ($rawFields as $field) {
                if (is_array($field)) {
                    $id = self::stringValue(self::stringKeyedArray($field), 'field_id');
                    if ($id !== null) {
                        $activeIds[$id] = true;
                    }
                }
            }
        }

        $tombstoneIds = [];
        foreach ($tombstones as $index => $tombstone) {
            $path = '$.tombstones[' . $index . ']';
            if (!is_array($tombstone)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path,
                    '墓碑必须是对象。',
                    '使用 {"field_id":"...","name":"...","deleted_in":"x.y.z"} 形状。',
                );
                continue;
            }
            $tombstone = self::stringKeyedArray($tombstone);
            $this->rejectUnknown($tombstone, self::TOMBSTONE_KEYS, $path, $errors);
            $this->requireKeys($tombstone, self::TOMBSTONE_KEYS, $path, $errors);
            foreach (self::TOMBSTONE_KEYS as $stringKey) {
                $this->validateNonEmptyString($tombstone, $stringKey, $path, $errors);
            }

            $fieldId = self::stringValue($tombstone, 'field_id');
            if ($fieldId !== null) {
                if (preg_match('/\Afld_[a-z][a-z0-9_]{2,63}\z/', $fieldId) !== 1) {
                    $errors[] = new ValidationError(
                        'invalid_format',
                        $path . '.field_id',
                        '墓碑 field_id 必须是 fld_ 开头的稳定小写蛇形标识。',
                        '改成被删除字段原来的 fld_<含义> 标识；不要新造或缩写。',
                    );
                }
                if (isset($tombstoneIds[$fieldId])) {
                    $errors[] = new ValidationError(
                        'duplicate_tombstone_field_id',
                        $path . '.field_id',
                        '同一个删除墓碑 field_id 被重复记录。',
                        '合并重复墓碑，只保留该字段第一次删除时的记录。',
                    );
                }
                $tombstoneIds[$fieldId] = true;
            }
            if ($fieldId !== null && isset($activeIds[$fieldId])) {
                $errors[] = new ValidationError(
                    'tombstone_field_id_reused',
                    $path . '.field_id',
                    '已删除字段的 field_id 不允许被新字段复用，否则旧授权可能被误放行。',
                    '给新字段分配全新的 field_id；墓碑 ID 永久保留。',
                );
            }
            $name = self::stringValue($tombstone, 'name');
            if ($name !== null && !self::isDatabaseIdentifier($name, self::DATABASE_IDENTIFIER_PATTERN)) {
                $errors[] = new ValidationError(
                    'invalid_format',
                    $path . '.name',
                    '墓碑字段名必须是 63 字节以内的小写蛇形列名。',
                    '记录被删除列原来的小写蛇形列名；双库共享上限是 63 字节。',
                );
            }
            if ($name !== null && in_array($name, $fieldNames, true)) {
                $errors[] = new ValidationError(
                    'tombstone_field_name_reused',
                    $path . '.name',
                    '已删除字段名被新字段复用，会破坏审计和权限演进可追踪性。',
                    '给新列换一个未被删除记录占用的列名。',
                );
            }
            $deletedIn = self::stringValue($tombstone, 'deleted_in');
            if ($deletedIn !== null && preg_match('/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)\z/', $deletedIn) !== 1) {
                $errors[] = new ValidationError(
                    'invalid_format',
                    $path . '.deleted_in',
                    'deleted_in 必须是语义版本。',
                    '记录删除该字段的蓝图版本，例如 1.1.0。',
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, array{type:?string,protection:string}> $fieldDefinitions
     * @param list<ValidationError> $errors
     */
    private function validateFixedMetrics(array $document, array $fieldDefinitions, array &$errors): void
    {
        $fieldNames = array_keys($fieldDefinitions);
        $metrics = array_key_exists('fixed_metrics', $document) ? $document['fixed_metrics'] : [];
        if (!is_array($metrics)) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.fixed_metrics',
                'fixed_metrics 必须是固定统计形状数组。',
                '使用数组；没有统计能力时写空数组 []。',
            );

            return;
        }

        if (!array_is_list($metrics)) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.fixed_metrics',
                'fixed_metrics 必须是按顺序排列的固定统计对象数组。',
                '把 fixed_metrics 改成 JSON 数组，不要写成对象。',
            );

            return;
        }

        $metricIds = [];
        foreach ($metrics as $index => $metric) {
            $path = '$.fixed_metrics[' . $index . ']';
            if (!is_array($metric)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path,
                    '固定统计项必须是对象。',
                    '使用包含 metric_id、subject、protection_subject、contribution_limit 的对象。',
                );
                continue;
            }
            $metric = self::stringKeyedArray($metric);
            $this->rejectUnknown($metric, self::METRIC_KEYS, $path, $errors);
            $this->requireKeys($metric, [
                'metric_id',
                'name',
                'subject',
                'protection_subject',
                'contribution_limit',
                'complementary_suppression_fields',
                'sensitive',
            ], $path, $errors);
            foreach (['metric_id', 'name', 'subject', 'protection_subject'] as $stringKey) {
                $this->validateNonEmptyString($metric, $stringKey, $path, $errors);
            }

            $metricId = self::stringValue($metric, 'metric_id');
            if ($metricId !== null) {
                if (preg_match('/\Amet_[a-z][a-z0-9_]{2,63}\z/', $metricId) !== 1) {
                    $errors[] = new ValidationError(
                        'invalid_format',
                        $path . '.metric_id',
                        'metric_id 必须是 met_ 开头的稳定小写蛇形标识。',
                        '改成 met_<含义> 形式；发布后不要修改。',
                    );
                }
                if (isset($metricIds[$metricId])) {
                    $errors[] = new ValidationError(
                        'duplicate_metric_id',
                        $path . '.metric_id',
                        '同一个 metric_id 被重复声明。',
                        '给每个固定统计形状分配唯一 metric_id。',
                    );
                }
                $metricIds[$metricId] = true;
            }

            $contributionLimit = self::positiveInteger($metric['contribution_limit'] ?? null);
            if ($contributionLimit === null) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path . '.contribution_limit',
                    'contribution_limit 必须是正整数，用于限制单一保护主体对统计结果的贡献。',
                    '设置为 1 或更大的整数。',
                );
            }

            /** @var array<string, list<string>> $metricReferences */
            $metricReferences = [];
            $protectionSubject = self::stringValue($metric, 'protection_subject');
            if ($protectionSubject !== null && !in_array($protectionSubject, $fieldNames, true)) {
                $errors[] = new ValidationError(
                    'unknown_protection_subject',
                    $path . '.protection_subject',
                    'protection_subject 必须引用 fields 中已声明的保护主体字段。',
                    '改成已声明字段名，例如 reporter_id；不要写自由文本。',
                );
            } elseif ($protectionSubject !== null) {
                $metricReferences[$protectionSubject][] = $path . '.protection_subject';
            }

            $suppression = $metric['complementary_suppression_fields'] ?? null;
            if (!is_array($suppression) || !array_is_list($suppression)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path . '.complementary_suppression_fields',
                    '互补抑制字段必须是字符串数组。',
                    '列出参与互补抑制判断的字段名数组；没有时写 []。',
                );
            } else {
                $seenSuppressions = [];
                foreach ($suppression as $suppressionIndex => $fieldName) {
                    $itemPath = $path . '.complementary_suppression_fields[' . $suppressionIndex . ']';
                    if (!is_string($fieldName) || $fieldName === '') {
                        $errors[] = new ValidationError(
                            'invalid_type',
                            $itemPath,
                            '互补抑制字段必须是字段名字符串。',
                            '改成 fields 中已声明的字段名。',
                        );
                        continue;
                    }
                    if (isset($seenSuppressions[$fieldName])) {
                        $errors[] = new ValidationError(
                            'duplicate_suppression_field',
                            $itemPath,
                            '互补抑制字段不允许重复。',
                            '每个字段只保留一次；重复项不会增加抑制效果。',
                        );
                    }
                    $seenSuppressions[$fieldName] = true;
                    if (!in_array($fieldName, $fieldNames, true)) {
                        $errors[] = new ValidationError(
                            'unknown_suppression_field',
                            $itemPath,
                            '互补抑制字段必须引用 fields 中已声明字段。',
                            '改成已声明字段名，或先在 fields 中补充字段契约。',
                        );
                    } else {
                        $metricReferences[$fieldName][] = $itemPath;
                    }
                }
            }

            $derivedSensitive = false;
            foreach ($metricReferences as $referencedField => $referencePaths) {
                $referencedProtection = $fieldDefinitions[$referencedField]['protection'];
                if ($referencedProtection === FieldProtection::SecretNever->value) {
                    foreach ($referencePaths as $referencePath) {
                        $errors[] = new ValidationError(
                            'secret_never_metric_reference',
                            $referencePath,
                            '指标和聚合不允许引用 secret_never 字段。',
                            '移除该引用；密钥材料不能进入统计、切片、抑制或聚合链路。',
                        );
                    }
                    continue;
                }
                if (in_array($referencedProtection, [
                    FieldProtection::InternalOnly->value,
                    FieldProtection::Masked->value,
                    FieldProtection::AggregateOnly->value,
                ], true)) {
                    $derivedSensitive = true;
                }
            }

            $sensitive = $metric['sensitive'] ?? null;
            if (!is_bool($sensitive)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path . '.sensitive',
                    'sensitive 必须是布尔值。',
                    '明确写 true 或 false；敏感统计必须显式标记。',
                );
            } elseif ($derivedSensitive && !$sensitive) {
                $errors[] = new ValidationError(
                    'sensitive_metric_underreported',
                    $path . '.sensitive',
                    '指标引用了 internal_only、masked 或 aggregate_only 字段，敏感性不能按作者自报降级。',
                    '把 sensitive 改成 true；敏感性以字段保护等级自动推导为准。',
                );
            }
            $effectiveSensitive = ($sensitive === true) || $derivedSensitive;
            $freeSlice = array_key_exists('free_slice_enabled', $metric) ? $metric['free_slice_enabled'] : false;
            if (!is_bool($freeSlice)) {
                $errors[] = new ValidationError(
                    'invalid_type',
                    $path . '.free_slice_enabled',
                    'free_slice_enabled 必须是布尔值。',
                    '明确写 true 或 false；首期敏感统计只能为 false。',
                );
            } elseif ($effectiveSensitive && $freeSlice === true) {
                $errors[] = new ValidationError(
                    'sensitive_metric_free_slice',
                    $path . '.free_slice_enabled',
                    '敏感指标不允许开启自由切片。',
                    '把 free_slice_enabled 改成 false，只允许固定统计形状输出。',
                );
            }
        }
    }

    /**
     * 已锁定 secret_never 的 field_id 改名后，指标引用新名字也必须按同一身份拒收。
     *
     * @param array<string, mixed> $candidateDocument
     * @param array<string, array{field_id:string,name:string,protection:string}> $candidateFields
     * @param array<string, true> $lockedSecretNeverFieldIds
     * @param list<ValidationError> $errors
     */
    private static function validateLockedSecretMetricReferences(
        array $candidateDocument,
        array $candidateFields,
        array $lockedSecretNeverFieldIds,
        array &$errors,
    ): void {
        if ($lockedSecretNeverFieldIds === []) {
            return;
        }
        $lockedNames = [];
        foreach (array_keys($lockedSecretNeverFieldIds) as $fieldId) {
            $candidateField = $candidateFields[$fieldId] ?? null;
            if ($candidateField !== null) {
                $lockedNames[$candidateField['name']] = true;
            }
        }
        if ($lockedNames === []) {
            return;
        }

        $metrics = $candidateDocument['fixed_metrics'] ?? [];
        if (!is_array($metrics)) {
            return;
        }
        foreach ($metrics as $metricIndex => $metric) {
            if (!is_array($metric)) {
                continue;
            }
            $metric = self::stringKeyedArray($metric);
            $path = '$.fixed_metrics[' . $metricIndex . ']';
            $protectionSubject = self::stringValue($metric, 'protection_subject');
            if ($protectionSubject !== null && isset($lockedNames[$protectionSubject])) {
                $errors[] = new ValidationError(
                    'secret_never_metric_reference',
                    $path . '.protection_subject',
                    '指标和聚合不允许引用已发布 secret_never 字段，即使该字段在新版改名或元数据被移除。',
                    '移除该引用；secret_never 按 field_id 永久锁定，不能靠改名或降级绕过。',
                );
            }
            $suppression = $metric['complementary_suppression_fields'] ?? [];
            if (!is_array($suppression)) {
                continue;
            }
            foreach ($suppression as $suppressionIndex => $fieldName) {
                if (is_string($fieldName) && isset($lockedNames[$fieldName])) {
                    $errors[] = new ValidationError(
                        'secret_never_metric_reference',
                        $path . '.complementary_suppression_fields[' . $suppressionIndex . ']',
                        '指标和聚合不允许引用已发布 secret_never 字段，即使该字段在新版改名或元数据被移除。',
                        '移除该引用；secret_never 按 field_id 永久锁定，不能靠改名或降级绕过。',
                    );
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $document
     * @param list<ValidationError> $errors
     */
    private function validateWriteTierProduction(array $document, array &$errors): void
    {
        $this->validateNonEmptyString($document, 'write_tier', '$', $errors);
        $writeTier = self::stringValue($document, 'write_tier');
        if ($writeTier !== null && WriteTier::tryFrom($writeTier) === null) {
            $errors[] = new ValidationError(
                'invalid_enum',
                '$.write_tier',
                'write_tier 必须是二期写档位中的合法值。',
                '使用 read_only、draft_write 或 sudo_approval；首期生产契约建议 read_only。',
            );
        }
        if (array_key_exists('production_enabled', $document) && !is_bool($document['production_enabled'])) {
            $errors[] = new ValidationError(
                'invalid_type',
                '$.production_enabled',
                'production_enabled 必须是布尔值。',
                '开发期契约写 false；只有显式允许进生产运行时子集的契约才写 true。',
            );
        }
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, array{field_id:string,name:string,protection:string}>
     */
    private static function activeFieldsById(array $document): array
    {
        $rawFields = $document['fields'] ?? [];
        if (!is_array($rawFields)) {
            return [];
        }
        $fields = [];
        foreach ($rawFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $field = self::stringKeyedArray($field);
            $fieldId = self::stringValue($field, 'field_id');
            $name = self::stringValue($field, 'name');
            $protectionValue = self::stringValue($field, 'protection') ?? FieldProtection::default()->value;
            $protection = self::isProtection($protectionValue) ? $protectionValue : FieldProtection::default()->value;
            if ($fieldId !== null && $name !== null && !isset($fields[$fieldId])) {
                $fields[$fieldId] = ['field_id' => $fieldId, 'name' => $name, 'protection' => $protection];
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, array{field_id:string,name:string}>
     */
    private static function activeFieldsByName(array $document): array
    {
        $rawFields = $document['fields'] ?? [];
        if (!is_array($rawFields)) {
            return [];
        }
        $fields = [];
        foreach ($rawFields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $field = self::stringKeyedArray($field);
            $fieldId = self::stringValue($field, 'field_id');
            $name = self::stringValue($field, 'name');
            if ($fieldId !== null && $name !== null && !isset($fields[$name])) {
                $fields[$name] = ['field_id' => $fieldId, 'name' => $name];
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, array{field_id:string,name:string,deleted_in:string}>
     */
    private static function tombstonesById(array $document): array
    {
        $rawTombstones = $document['tombstones'] ?? [];
        if (!is_array($rawTombstones)) {
            return [];
        }
        $tombstones = [];
        foreach ($rawTombstones as $tombstone) {
            if (!is_array($tombstone)) {
                continue;
            }
            $tombstone = self::stringKeyedArray($tombstone);
            $fieldId = self::stringValue($tombstone, 'field_id');
            $name = self::stringValue($tombstone, 'name');
            $deletedIn = self::stringValue($tombstone, 'deleted_in');
            if ($fieldId !== null && $name !== null && $deletedIn !== null && !isset($tombstones[$fieldId])) {
                $tombstones[$fieldId] = ['field_id' => $fieldId, 'name' => $name, 'deleted_in' => $deletedIn];
            }
        }

        return $tombstones;
    }

    private static function isDatabaseIdentifier(string $value, string $pattern): bool
    {
        return strlen($value) <= 63 && preg_match($pattern, $value) === 1;
    }

    private static function isContractVersion(?string $version): bool
    {
        return $version !== null && preg_match('/\A(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\z/', $version) === 1;
    }

    /** @param array<string, mixed> $data */
    private static function stringValue(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array<mixed, mixed> $data
     * @return array<string, mixed>
     */
    private static function stringKeyedArray(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private static function isProtection(string $value): bool
    {
        return FieldProtection::tryFrom($value) instanceof FieldProtection;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (is_int($value) && $value >= 1) {
            return $value;
        }
        if (
            is_float($value)
            && is_finite($value)
            && $value >= 1.0
            && $value < self::INT64_EXCLUSIVE_FLOAT_BOUND
            && floor($value) === $value
        ) {
            $integer = (int) $value;
            if ($integer >= 1) {
                return $integer;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $field */
    private static function hasCredentialSemantic(array $field): bool
    {
        $nameAndSemantic = [];
        $allParts = [];
        foreach (['name', 'semantic', 'comment'] as $key) {
            $value = $field[$key] ?? null;
            if (is_string($value)) {
                $normalizedValue = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $value) ?? $value;
                $normalizedValue = preg_replace('/[-\s]+/', '_', $normalizedValue) ?? $normalizedValue;
                $lowerValue = strtolower($normalizedValue);
                $allParts[] = $lowerValue;
                if ($key !== 'comment') {
                    $nameAndSemantic[] = $lowerValue;
                }
            }
        }
        $allText = implode(' ', $allParts);
        foreach (self::CREDENTIAL_WORDS as $word) {
            $pattern = '/(^|[_\W])' . preg_quote($word, '/') . '([_\W]|$)/';
            if (preg_match($pattern, $allText) === 1) {
                return true;
            }
        }

        foreach ($nameAndSemantic as $value) {
            if ($value === 'key') {
                return true;
            }
        }
        foreach (self::CREDENTIAL_WORDS_ZH as $word) {
            if (str_contains($allText, $word)) {
                return true;
            }
        }

        return false;
    }
}
