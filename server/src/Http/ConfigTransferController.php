<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use support\Request;
use support\Response;
use Throwable;
use Webman\Http\UploadFile;

/** 配置与字典导入导出。导出同步生成私有 JSON 文件，导入先落短时效预检批次再确认。 */
final class ConfigTransferController
{
    private const FORMAT = 'sandadmin.config-dictionary.v1';
    private const MAX_UPLOAD_BYTES = 2097152;
    private const BATCH_SECONDS = 1800;

    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function exports(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:config-transfer:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $orgKey = $this->orgKey();
            $where = ' WHERE org_key = ?';
            $params = [$orgKey];
            $kind = $request->get('kind');
            if (is_string($kind) && in_array($kind, ['config', 'dictionary', 'all'], true)) {
                $where .= ' AND kind = ?';
                $params[] = $kind;
            }
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_export_task' . $where, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, kind, state, file_name, create_time, finish_time, error_message FROM sand_system_export_task' . $where . ' ORDER BY id DESC LIMIT ' . $pageSize . ' OFFSET ' . (($page - 1) * $pageSize),
                $params,
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->transferItem($row);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function createExport(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:config-transfer:export');
            $body = RequestBody::parse($request);
            $kind = is_string($body['kind'] ?? null) ? $body['kind'] : 'all';
            if (!in_array($kind, ['config', 'dictionary', 'all'], true)) {
                throw OrgException::invalid(['kind' => [ErrorText::detail('transfer_kind_invalid')]]);
            }
            $configKeys = $this->stringListInput($body['config_keys'] ?? null, 'config_keys');
            $dictTypes = $this->stringListInput($body['dict_types'] ?? null, 'dict_types');
            $orgKey = $this->orgKey();
            $id = SnowflakeRuntime::next();
            $payload = $this->exportPayload($kernel, $orgKey, $kind, $configKeys, $dictTypes);
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $dir = $this->transferDir();
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new \RuntimeException('transfer_directory_unavailable');
            }
            $fileName = 'sandadmin-transfer-' . $id . '.json';
            $path = $dir . '/' . $fileName;
            if (file_put_contents($path, $json, LOCK_EX) === false) {
                throw new \RuntimeException('transfer_file_write_failed');
            }
            chmod($path, 0640);
            $kernel->connection->executeStatement(
                'INSERT INTO sand_system_export_task (id, org_key, kind, state, file_name, file_path, finish_time) VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
                [$id, $orgKey, $kind, 'succeeded', $fileName, $path],
            );
            $row = $kernel->connection->fetchAssociative(
                'SELECT id, kind, state, file_name, create_time, finish_time, error_message FROM sand_system_export_task WHERE id = ? AND org_key = ?',
                [$id, $orgKey],
            );

            return ApiOutcome::ok(is_array($row) ? $this->transferItem($row) : [], $requestId);
        });
    }

    public function downloadExport(Request $request, string $task_id): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }
            $this->requirePermission($kernel, $request, 'ops:config-transfer:export');
            if (preg_match('/^\d+$/', $task_id) !== 1) {
                throw OrgException::invalid(['task_id' => [ErrorText::detail('field_invalid')]]);
            }
            $row = $kernel->connection->fetchAssociative(
                'SELECT file_name, file_path, state FROM sand_system_export_task WHERE id = ? AND org_key = ?',
                [(int) $task_id, $this->orgKey()],
            );
            if (!is_array($row) || OrgSql::str($row['state'] ?? null) !== 'succeeded') {
                throw OrgException::transferBatchNotFound();
            }
            $path = OrgSql::str($row['file_path'] ?? null);
            $root = realpath($this->transferDir());
            $real = realpath($path);
            if (!is_string($root) || !is_string($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || !is_file($real)) {
                throw OrgException::transferBatchNotFound();
            }
            $content = file_get_contents($real);
            if (!is_string($content)) {
                throw OrgException::transferBatchNotFound();
            }
            $name = OrgSql::str($row['file_name'] ?? null);
            if ($name === '' || strpbrk($name, "\\/\r\n\"") !== false) {
                $name = 'sandadmin-transfer-' . $task_id . '.json';
            }

            return new Response(200, [
                'Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
                'X-Request-Id' => $requestId,
            ], $content);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('ConfigTransferController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    public function precheckImport(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:config-transfer:import');
            $upload = $request->file('file');
            if (!$upload instanceof UploadFile || !$upload->isValid()) {
                throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_required')]]);
            }
            $size = $upload->getSize();
            if (!is_int($size) || $size < 1 || $size > self::MAX_UPLOAD_BYTES) {
                throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_size_invalid')]]);
            }
            $raw = file_get_contents($upload->getPathname());
            if (!is_string($raw)) {
                throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_required')]]);
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_format_invalid')]]);
            }
            $fileName = $upload->getUploadName();
            $fileName = is_string($fileName) && trim($fileName) !== '' ? basename($fileName) : 'import.json';
            $orgKey = $this->orgKey();
            $analysis = $this->analyze($kernel, $this->stringKeyed($decoded), $orgKey);
            $id = SnowflakeRuntime::next();
            $expire = new \DateTimeImmutable('+' . self::BATCH_SECONDS . ' seconds', new \DateTimeZone('UTC'));
            $dialect = SqlDialect::fromConnection($kernel->connection);
            $payloadJson = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $kernel->connection->executeStatement(
                'INSERT INTO sand_system_import_batch (id, org_key, file_name, payload_json, state, expire_time) VALUES (:id, :org_key, :file_name, ' . $dialect->jsonParameter(':payload_json') . ', :state, :expire_time)',
                [
                    'id' => $id,
                    'org_key' => $orgKey,
                    'file_name' => mb_substr($fileName, 0, 255),
                    'payload_json' => $payloadJson,
                    'state' => 'pending',
                    'expire_time' => $dialect->formatTime($expire),
                ],
            );

            return ApiOutcome::ok([
                'batch_id' => (string) $id,
                'file_name' => $fileName,
                'row_count' => $analysis['row_count'],
                'change_count' => $analysis['change_count'],
                'issue_count' => $analysis['issue_count'],
                'expires_time' => $expire->format('Y-m-d\TH:i:s\Z'),
                'items' => $analysis['items'],
            ], $requestId);
        });
    }

    public function confirmImport(Request $request, string $batch_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($batch_id): array {
            $actor = $this->requirePermission($kernel, $request, 'ops:config-transfer:import');
            if (preg_match('/^\d+$/', $batch_id) !== 1) {
                throw OrgException::invalid(['batch_id' => [ErrorText::detail('field_invalid')]]);
            }
            $orgKey = $this->orgKey();
            $row = $kernel->connection->fetchAssociative(
                'SELECT id, file_name, payload_json, state, expire_time FROM sand_system_import_batch WHERE id = ? AND org_key = ?',
                [(int) $batch_id, $orgKey],
            );
            if (!is_array($row) || OrgSql::str($row['state'] ?? null) !== 'pending' || !$this->futureTime($row['expire_time'] ?? null)) {
                throw OrgException::transferBatchNotFound();
            }
            $decoded = $this->decodeJsonObject($row['payload_json'] ?? null);
            if ($decoded === []) {
                throw OrgException::transferBatchNotFound();
            }
            $analysis = $this->analyze($kernel, $decoded, $orgKey);
            $this->assertImportConfigAllowed($analysis['valid_config'], $actor);
            $kernel->connection->transactional(function () use ($kernel, $analysis, $orgKey, $actor, $batch_id): void {
                $this->applyConfigRows($kernel, $analysis['valid_config']);
                $this->applyDictionaryRows($kernel, $analysis['valid_dictionary'], $actor);
                $kernel->connection->executeStatement(
                    'UPDATE sand_system_import_batch SET state = ?, update_time = CURRENT_TIMESTAMP WHERE id = ? AND org_key = ?',
                    ['confirmed', (int) $batch_id, $orgKey],
                );
            });
            $taskId = SnowflakeRuntime::next();
            $kind = $this->payloadKind($decoded);
            $fileName = OrgSql::str($row['file_name'] ?? null);
            $kernel->connection->executeStatement(
                'INSERT INTO sand_system_export_task (id, org_key, kind, state, file_name, file_path, finish_time) VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)',
                [$taskId, $orgKey, $kind, 'succeeded', $fileName === '' ? 'import.json' : $fileName, null],
            );
            $task = $kernel->connection->fetchAssociative(
                'SELECT id, kind, state, file_name, create_time, finish_time, error_message FROM sand_system_export_task WHERE id = ? AND org_key = ?',
                [$taskId, $orgKey],
            );

            return ApiOutcome::ok(is_array($task) ? $this->transferItem($task) : [], $requestId);
        });
    }

    /**
     * @param list<string> $configKeys
     * @param list<string> $dictTypes
     * @return array<string, mixed>
     */
    private function exportPayload(BizKernel $kernel, string $orgKey, string $kind, array $configKeys, array $dictTypes): array
    {
        $config = [];
        if ($kind !== 'dictionary') {
            $rows = $kernel->connection->fetchAllAssociative(
                "SELECT scope, owner_key, config_key, value_text FROM sand_system_config_value WHERE delete_time IS NULL AND (scope = 'platform' OR (scope = 'org' AND owner_key = ?)) ORDER BY scope, owner_key, config_key",
                [$orgKey],
            );
            foreach ($rows as $row) {
                $key = OrgSql::str($row['config_key'] ?? null);
                if ($configKeys !== [] && !in_array($key, $configKeys, true)) {
                    continue;
                }
                $config[] = [
                    'scope' => OrgSql::str($row['scope'] ?? null),
                    'owner_key' => OrgSql::str($row['owner_key'] ?? null),
                    'config_key' => $key,
                    'value_text' => OrgSql::str($row['value_text'] ?? null),
                ];
            }
        }
        $dictionary = [];
        if ($kind !== 'config') {
            $types = $kernel->connection->fetchAllAssociative(
                'SELECT id, code, name, kind, remark, revision FROM sand_system_dict_type ORDER BY name'
            );
            foreach ($types as $type) {
                $code = OrgSql::str($type['code'] ?? null);
                $name = OrgSql::str($type['name'] ?? null);
                if ($dictTypes !== [] && !in_array($code, $dictTypes, true) && !in_array($name, $dictTypes, true)) {
                    continue;
                }
                $items = $kernel->connection->fetchAllAssociative(
                    'SELECT label, value, parent_value, color, is_default, status, sort FROM sand_system_dict_item WHERE type_id = ? ORDER BY sort, value',
                    [OrgSql::int($type['id'] ?? null)],
                );
                $outItems = [];
                foreach ($items as $item) {
                    $outItems[] = $this->dictionaryItemOut($item);
                }
                $dictionary[] = [
                    'type' => [
                        'code' => $code,
                        'name' => $name,
                        'kind' => OrgSql::str($type['kind'] ?? null) === 'tree' ? 'tree' : 'enum',
                        'remark' => is_string($type['remark'] ?? null) ? $type['remark'] : null,
                    ],
                    'items' => $outItems,
                ];
            }
        }

        return [
            'format' => self::FORMAT,
            'kind' => $kind,
            'exported_time' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'config' => $config,
            'dictionary' => $dictionary,
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array{row_count: int, change_count: int, issue_count: int, items: list<array<string, mixed>>, valid_config: list<array{scope: string, owner_key: string, config_key: string, value_text: string}>, valid_dictionary: list<array{type: array{code: string, name: string, kind: string, remark: string|null}, items: list<array{label: string, value: string, parent_value: string|null, color: string|null, is_default: bool, status: int, sort: int}>}>}
     */
    private function analyze(BizKernel $kernel, array $decoded, string $orgKey): array
    {
        if (($decoded['format'] ?? null) !== self::FORMAT) {
            throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_format_invalid')]]);
        }
        $parsed = $this->parseRows($decoded, $orgKey);
        $currentConfig = $this->currentConfig($kernel, $orgKey);
        $currentDictionary = $this->currentDictionary($kernel);
        $items = [];
        $issueCount = 0;
        $changeCount = 0;
        $rowCount = count($parsed['config']) + count($parsed['dictionary']);
        foreach ($parsed['config'] as $index => $row) {
            $key = $row['config_key'];
            $before = $currentConfig[$row['scope'] . "\n" . $row['owner_key'] . "\n" . $key] ?? null;
            $after = $row['value_text'];
            $issues = $parsed['config_issues'][$index] ?? [];
            $issueCount += count($issues);
            $change = $before === null ? 'create' : ($before === $after ? 'unchanged' : 'update');
            if ($change !== 'unchanged') {
                $changeCount++;
            }
            $items[] = $this->diffItem('config', $key, $change, $before, $after, $issues);
        }
        foreach ($parsed['dictionary'] as $index => $row) {
            $name = $row['type']['name'];
            $before = $currentDictionary[$name] ?? null;
            $after = ['type' => $row['type'], 'items' => $row['items']];
            $issues = $parsed['dictionary_issues'][$index] ?? [];
            $issueCount += count($issues);
            $change = $before === null ? 'create' : ($this->canonical($before) === $this->canonical($after) ? 'unchanged' : 'update');
            if ($change !== 'unchanged') {
                $changeCount++;
            }
            $items[] = $this->diffItem('dictionary', $name, $change, $before, $after, $issues);
        }
        if ($rowCount > 10000) {
            throw OrgException::invalid(['file' => [ErrorText::detail('transfer_rows_too_many')]]);
        }

        return [
            'row_count' => $rowCount,
            'change_count' => $changeCount,
            'issue_count' => $issueCount,
            'items' => array_slice($items, 0, 500),
            'valid_config' => $parsed['valid_config'],
            'valid_dictionary' => $parsed['valid_dictionary'],
        ];
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array{config: list<array{scope: string, owner_key: string, config_key: string, value_text: string}>, dictionary: list<array{type: array{code: string, name: string, kind: string, remark: string|null}, items: list<array{label: string, value: string, parent_value: string|null, color: string|null, is_default: bool, status: int, sort: int}>}>, config_issues: array<int, list<array<string, mixed>>>, dictionary_issues: array<int, list<array<string, mixed>>>, valid_config: list<array{scope: string, owner_key: string, config_key: string, value_text: string}>, valid_dictionary: list<array{type: array{code: string, name: string, kind: string, remark: string|null}, items: list<array{label: string, value: string, parent_value: string|null, color: string|null, is_default: bool, status: int, sort: int}>}>}
     */
    private function parseRows(array $decoded, string $orgKey): array
    {
        $config = [];
        $dictionary = [];
        $configIssues = [];
        $dictionaryIssues = [];
        $validConfig = [];
        $validDictionary = [];
        $rawConfig = $decoded['config'] ?? [];
        $rawDictionary = $decoded['dictionary'] ?? [];
        if (!is_array($rawConfig) || !is_array($rawDictionary)) {
            throw OrgException::invalid(['file' => [ErrorText::detail('transfer_file_format_invalid')]]);
        }
        $seenConfig = [];
        $index = -1;
        foreach ($rawConfig as $entry) {
            $index++;
            $issues = [];
            $row = ['scope' => 'platform', 'owner_key' => 'platform', 'config_key' => '', 'value_text' => ''];
            if (!is_array($entry) || array_is_list($entry)) {
                $issues[] = $this->issue(null, 'config', 'error', ErrorText::detail('transfer_row_shape_invalid'));
            } else {
                $scope = is_string($entry['scope'] ?? null) ? $entry['scope'] : 'platform';
                $owner = is_string($entry['owner_key'] ?? null) ? $entry['owner_key'] : 'platform';
                $key = is_string($entry['config_key'] ?? null) ? trim($entry['config_key']) : '';
                $value = $entry['value_text'] ?? null;
                if (!in_array($scope, ['platform', 'org'], true) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $owner) !== 1) {
                    $issues[] = $this->issue(null, 'scope', 'error', ErrorText::detail('transfer_scope_invalid'));
                }
                if ($scope === 'org' && $owner !== $orgKey) {
                    $issues[] = $this->issue(null, 'owner_key', 'error', ErrorText::detail('transfer_org_mismatch'));
                }
                if ($key === '' || strlen($key) > 128) {
                    $issues[] = $this->issue(null, 'config_key', 'error', ErrorText::detail('transfer_config_key_invalid'));
                }
                if (!is_string($value) || strlen($value) > 65535) {
                    $issues[] = $this->issue(null, 'value_text', 'error', ErrorText::detail('transfer_config_value_invalid'));
                }
                $dedupe = $scope . "\n" . $owner . "\n" . $key;
                if (isset($seenConfig[$dedupe])) {
                    $issues[] = $this->issue(null, 'config_key', 'error', ErrorText::detail('transfer_duplicate_config'));
                }
                $seenConfig[$dedupe] = true;
                $row = ['scope' => $scope, 'owner_key' => $owner, 'config_key' => $key, 'value_text' => is_string($value) ? $value : ''];
            }
            $config[] = $row;
            $configIssues[$index] = $issues;
            if ($issues === []) {
                $validConfig[] = $row;
            }
        }
        $seenTypes = [];
        $index = -1;
        foreach ($rawDictionary as $entry) {
            $index++;
            $issues = [];
            $type = ['code' => '', 'name' => '', 'kind' => 'enum', 'remark' => null];
            $items = [];
            if (!is_array($entry) || array_is_list($entry) || !is_array($entry['type'] ?? null) || !is_array($entry['items'] ?? null)) {
                $issues[] = $this->issue(null, 'dictionary', 'error', ErrorText::detail('transfer_row_shape_invalid'));
            } else {
                $rawType = $entry['type'];
                $code = is_string($rawType['code'] ?? null) ? trim($rawType['code']) : '';
                $name = is_string($rawType['name'] ?? null) ? trim($rawType['name']) : '';
                $kind = is_string($rawType['kind'] ?? null) ? $rawType['kind'] : 'enum';
                if ($code === '' || strlen($code) > 64 || $name === '' || mb_strlen($name) > 20) {
                    $issues[] = $this->issue(null, 'type', 'error', ErrorText::detail('transfer_dictionary_type_invalid'));
                }
                if (!in_array($kind, ['enum', 'tree'], true)) {
                    $issues[] = $this->issue(null, 'kind', 'error', ErrorText::detail('transfer_dictionary_kind_invalid'));
                }
                if (isset($seenTypes[$name])) {
                    $issues[] = $this->issue(null, 'name', 'error', ErrorText::detail('transfer_duplicate_dictionary'));
                }
                $seenTypes[$name] = true;
                $remark = $rawType['remark'] ?? null;
                $type = ['code' => $code, 'name' => $name, 'kind' => $kind, 'remark' => is_string($remark) ? mb_substr($remark, 0, 100) : null];
                $seenValues = [];
                $defaultCount = 0;
                foreach ($entry['items'] as $itemIndex => $rawItem) {
                    if (!is_array($rawItem) || array_is_list($rawItem)) {
                        $issues[] = $this->issue($itemIndex + 1, 'items', 'error', ErrorText::detail('transfer_row_shape_invalid'));
                        continue;
                    }
                    $label = is_string($rawItem['label'] ?? null) ? trim($rawItem['label']) : '';
                    $value = is_string($rawItem['value'] ?? null) ? trim($rawItem['value']) : '';
                    if ($label === '' || mb_strlen($label) > 20 || $value === '' || strlen($value) > 64) {
                        $issues[] = $this->issue($itemIndex + 1, 'label', 'error', ErrorText::detail('transfer_dictionary_item_invalid'));
                    }
                    if (isset($seenValues[$value])) {
                        $issues[] = $this->issue($itemIndex + 1, 'value', 'error', ErrorText::detail('transfer_duplicate_value'));
                    }
                    $seenValues[$value] = true;
                    $isDefault = ($rawItem['is_default'] ?? null) === true;
                    if ($isDefault) {
                        $defaultCount++;
                    }
                    $status = is_numeric($rawItem['status'] ?? null) ? (int) $rawItem['status'] : 1;
                    if (!in_array($status, [1, 2], true)) {
                        $issues[] = $this->issue($itemIndex + 1, 'status', 'error', ErrorText::detail('transfer_status_invalid'));
                        $status = 1;
                    }
                    $parent = $rawItem['parent_value'] ?? null;
                    $color = $rawItem['color'] ?? null;
                    $items[] = [
                        'label' => $label,
                        'value' => $value,
                        'parent_value' => is_string($parent) && $parent !== '' ? $parent : null,
                        'color' => is_string($color) && $color !== '' ? $color : null,
                        'is_default' => $isDefault,
                        'status' => $status,
                        'sort' => is_numeric($rawItem['sort'] ?? null) ? (int) $rawItem['sort'] : 0,
                    ];
                }
                if ($defaultCount > 1) {
                    $issues[] = $this->issue(null, 'is_default', 'error', ErrorText::detail('transfer_default_many'));
                }
                if ($kind === 'tree') {
                    $values = [];
                    foreach ($items as $item) {
                        $values[$item['value']] = true;
                    }
                    foreach ($items as $itemIndex => $item) {
                        if ($item['parent_value'] !== null && !isset($values[$item['parent_value']])) {
                            $issues[] = $this->issue($itemIndex + 1, 'parent_value', 'warning', ErrorText::detail('transfer_parent_missing'));
                        }
                    }
                }
            }
            $row = ['type' => $type, 'items' => $items];
            $dictionary[] = $row;
            $dictionaryIssues[$index] = $issues;
            if (!$this->hasErrorIssue($issues)) {
                $validDictionary[] = $row;
            }
        }

        return [
            'config' => $config,
            'dictionary' => $dictionary,
            'config_issues' => $configIssues,
            'dictionary_issues' => $dictionaryIssues,
            'valid_config' => $validConfig,
            'valid_dictionary' => $validDictionary,
        ];
    }


    /**
     * 平台配置写是在导入权限之上的独立授权；组织管理员能导入组织配置，
     * 不能借文件形状把 platform 配置一起写进去。
     *
     * @param list<array{scope: string, owner_key: string, config_key: string, value_text: string}> $rows
     */
    private function assertImportConfigAllowed(array $rows, OrgActor $actor): void
    {
        foreach ($rows as $row) {
            if ($row['scope'] !== 'platform') {
                continue;
            }
            if (!$actor->isSuper && !$actor->can('system:config:platform:update')) {
                throw OrgException::denied();
            }
        }
    }

    /** @return array<string, string> */
    private function currentConfig(BizKernel $kernel, string $orgKey): array
    {
        $rows = $kernel->connection->fetchAllAssociative(
            "SELECT scope, owner_key, config_key, value_text FROM sand_system_config_value WHERE delete_time IS NULL AND (scope = 'platform' OR (scope = 'org' AND owner_key = ?))",
            [$orgKey],
        );
        $out = [];
        foreach ($rows as $row) {
            $out[OrgSql::str($row['scope'] ?? null) . "\n" . OrgSql::str($row['owner_key'] ?? null) . "\n" . OrgSql::str($row['config_key'] ?? null)] = OrgSql::str($row['value_text'] ?? null);
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function currentDictionary(BizKernel $kernel): array
    {
        $types = $kernel->connection->fetchAllAssociative('SELECT id, code, name, kind, remark FROM sand_system_dict_type ORDER BY name');
        $out = [];
        foreach ($types as $type) {
            $items = $kernel->connection->fetchAllAssociative(
                'SELECT label, value, parent_value, color, is_default, status, sort FROM sand_system_dict_item WHERE type_id = ? ORDER BY sort, value',
                [OrgSql::int($type['id'] ?? null)],
            );
            $outItems = [];
            foreach ($items as $item) {
                $outItems[] = $this->dictionaryItemOut($item);
            }
            $out[OrgSql::str($type['name'] ?? null)] = [
                'type' => [
                    'code' => OrgSql::str($type['code'] ?? null),
                    'name' => OrgSql::str($type['name'] ?? null),
                    'kind' => OrgSql::str($type['kind'] ?? null) === 'tree' ? 'tree' : 'enum',
                    'remark' => is_string($type['remark'] ?? null) ? $type['remark'] : null,
                ],
                'items' => $outItems,
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function dictionaryItemOut(array $row): array
    {
        return [
            'label' => OrgSql::str($row['label'] ?? null),
            'value' => OrgSql::str($row['value'] ?? null),
            'parent_value' => is_string($row['parent_value'] ?? null) ? $row['parent_value'] : null,
            'color' => is_string($row['color'] ?? null) ? $row['color'] : null,
            'is_default' => $this->truthy($row['is_default'] ?? null),
            'status' => OrgSql::int($row['status'] ?? null),
            'sort' => OrgSql::int($row['sort'] ?? null),
        ];
    }

    /** @param list<array{scope: string, owner_key: string, config_key: string, value_text: string}> $rows */
    private function applyConfigRows(BizKernel $kernel, array $rows): void
    {
        $dialect = SqlDialect::fromConnection($kernel->connection);
        $upsert = $dialect->upsertClause(['scope', 'owner_key', 'config_key'], ['value_text' => null, 'update_time' => 'CURRENT_TIMESTAMP', 'delete_time' => 'NULL']);
        foreach ($rows as $row) {
            $kernel->connection->executeStatement(
                'INSERT INTO sand_system_config_event (scope, owner_key, config_key, action) VALUES (?, ?, ?, ?)',
                [$row['scope'], $row['owner_key'], $row['config_key'], 'write'],
            );
            $kernel->connection->executeStatement(
                'INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text) VALUES (?, ?, ?, ?) ' . $upsert,
                [$row['scope'], $row['owner_key'], $row['config_key'], $row['value_text']],
            );
        }
    }

    /**
     * @param list<array{type: array{code: string, name: string, kind: string, remark: string|null}, items: list<array{label: string, value: string, parent_value: string|null, color: string|null, is_default: bool, status: int, sort: int}>}> $rows
     */
    private function applyDictionaryRows(BizKernel $kernel, array $rows, OrgActor $actor): void
    {
        $dialect = SqlDialect::fromConnection($kernel->connection);
        foreach ($rows as $row) {
            $type = $row['type'];
            $existing = $kernel->connection->fetchAssociative(
                'SELECT id FROM sand_system_dict_type WHERE name = ? OR code = ? ORDER BY id LIMIT 1',
                [$type['name'], $type['code']],
            );
            if (is_array($existing)) {
                $typeId = OrgSql::int($existing['id'] ?? null);
                $kernel->connection->executeStatement(
                    'UPDATE sand_system_dict_type SET code = ?, name = ?, kind = ?, remark = ?, revision = revision + 1, update_time = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?',
                    [$type['code'], $type['name'], $type['kind'], $type['remark'], $actor->userId, $typeId],
                );
            } else {
                $kernel->connection->executeStatement(
                    'INSERT INTO sand_system_dict_type (code, name, kind, remark, revision, is_system, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$type['code'], $type['name'], $type['kind'], $type['remark'], 1, $dialect->booleanValue(false), $actor->userId, $actor->userId],
                );
                $typeId = OrgSql::int($kernel->connection->lastInsertId());
            }
            $upsert = $dialect->upsertClause(['type_id', 'value'], [
                'label' => null,
                'parent_value' => null,
                'color' => null,
                'is_default' => null,
                'status' => null,
                'sort' => null,
                'update_time' => 'CURRENT_TIMESTAMP',
                'updated_by' => null,
            ]);
            foreach ($row['items'] as $item) {
                $kernel->connection->executeStatement(
                    'INSERT INTO sand_system_dict_item (type_id, label, value, parent_value, color, is_default, status, sort, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ' . $upsert,
                    [$typeId, $item['label'], $item['value'], $item['parent_value'], $item['color'], $dialect->booleanValue($item['is_default']), $item['status'], $item['sort'], $actor->userId, $actor->userId],
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function transferItem(array $row): array
    {
        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'kind' => OrgSql::str($row['kind'] ?? null),
            'state' => OrgSql::str($row['state'] ?? null),
            'file_name' => is_string($row['file_name'] ?? null) ? $row['file_name'] : null,
            'create_time' => OrgSql::time($row['create_time'] ?? null),
            'finish_time' => OrgSql::time($row['finish_time'] ?? null),
            'error_message' => is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @return array<string, mixed>
     */
    private function diffItem(string $targetType, string $targetKey, string $change, mixed $before, mixed $after, array $issues): array
    {
        return [
            'id' => (string) SnowflakeRuntime::next(),
            'target_type' => $targetType,
            'target_key' => $targetKey,
            'change_type' => $change,
            'before' => $before,
            'after' => $after,
            'issues' => $issues,
        ];
    }

    /** @return array<string, mixed> */
    private function issue(?int $line, string $field, string $level, string $message): array
    {
        return ['line_no' => $line, 'field' => $field, 'level' => $level, 'message' => $message];
    }

    /** @param list<array<string, mixed>> $issues */
    private function hasErrorIssue(array $issues): bool
    {
        foreach ($issues as $issue) {
            if (($issue['level'] ?? null) === 'error') {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $value */
    private function canonical(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function stringListInput(mixed $raw, string $field): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw OrgException::invalid([$field => [ErrorText::detail('field_invalid')]]);
        }
        $out = [];
        foreach ($raw as $value) {
            if (!is_string($value) || trim($value) === '' || strlen($value) > 128) {
                throw OrgException::invalid([$field => [ErrorText::detail('field_invalid')]]);
            }
            $trimmed = trim($value);
            if (!in_array($trimmed, $out, true)) {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $decoded
     * @return array<string, mixed>
     */
    private function stringKeyed(array $decoded): array
    {
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function decodeJsonObject(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        return $this->stringKeyed($decoded);
    }

    /** @param array<string, mixed> $decoded */
    private function payloadKind(array $decoded): string
    {
        $kind = $decoded['kind'] ?? null;
        if (is_string($kind) && in_array($kind, ['config', 'dictionary', 'all'], true)) {
            return $kind;
        }
        $hasConfig = is_array($decoded['config'] ?? null) && $decoded['config'] !== [];
        $hasDictionary = is_array($decoded['dictionary'] ?? null) && $decoded['dictionary'] !== [];

        return $hasConfig && $hasDictionary ? 'all' : ($hasDictionary ? 'dictionary' : 'config');
    }

    private function futureTime(mixed $raw): bool
    {
        if (!is_string($raw) || trim($raw) === '') {
            return false;
        }
        try {
            return (new \DateTimeImmutable($raw, new \DateTimeZone('UTC')))->getTimestamp() > time();
        } catch (\Exception) {
            return false;
        }
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function transferDir(): string
    {
        return dirname(__DIR__, 2) . '/runtime/config-transfers';
    }

    private function orgKey(): string
    {
        return (new OrgContextStore())->requireCurrent()->org()->shardKey();
    }

    private function actor(BizKernel $kernel, Request $request): OrgActor
    {
        $actor = $kernel->principal->resolve($request);
        if ($actor === null) {
            throw OrgException::unauthenticated();
        }

        return $actor;
    }

    private function requirePermission(BizKernel $kernel, Request $request, string $permission): OrgActor
    {
        $actor = $this->actor($kernel, $request);
        if (!$actor->can($permission)) {
            throw OrgException::denied();
        }

        return $actor;
    }

    /** @return array{int, int} */
    private function pageQuery(Request $request): array
    {
        $page = is_numeric($request->get('page')) ? max(1, (int) $request->get('page')) : 1;
        $size = is_numeric($request->get('page_size')) ? (int) $request->get('page_size') : 20;

        return [$page, min(100, max(1, $size))];
    }

    /** @param \Closure(BizKernel, Request, string): array{status: int, body: array<string, mixed>} $work */
    private function run(Request $request, \Closure $work): Response
    {
        $requestId = $this->contexts->ensure($request)->requestId;
        try {
            $kernel = BizKernel::fromWebman();
            if ($kernel === null) {
                return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
            }

            /** @var array{status: int, body: array<string, mixed>} $outcome */
            $outcome = $work->__invoke($kernel, $request, $requestId);

            return $this->send($outcome);
        } catch (OrgException $error) {
            return $this->send(ApiOutcome::fail($error->status, $error->errorCode, $error->getMessage(), $error->fields, $requestId));
        } catch (Throwable $error) {
            error_log('ConfigTransferController 异常 ' . $error::class . ': ' . $error->getMessage());

            return $this->send(ApiOutcome::fail(500, ErrorCodeRegistry::INTERNAL_ERROR, ErrorText::forCode(ErrorCodeRegistry::INTERNAL_ERROR), [], $requestId));
        }
    }

    /** @param array{status: int, body: array<string, mixed>} $outcome */
    private function send(array $outcome): Response
    {
        $requestId = $outcome['body']['request_id'] ?? '';

        return new Response(
            $outcome['status'],
            ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-Id' => is_string($requestId) ? $requestId : ''],
            (string) json_encode($outcome['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
