<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\ScheduleTitle;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Task\PdoTaskStore;
use support\Request;
use support\Response;
use Throwable;

/** 运维任务、调度、服务监控与外观设置。 */
final class OpsController
{
    private readonly RequestContextStore $contexts;

    public function __construct(?RequestContextStore $contexts = null)
    {
        $this->contexts = $contexts ?? new RequestContextStore();
    }

    public function taskRuns(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:task:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $where = [];
            $params = [];
            $type = $this->queryString($request, 'type');
            if ($type !== null) {
                $where[] = 'type = ?';
                $params[] = $type;
            }
            $state = $this->queryString($request, 'state');
            $deadSql = $this->payloadTimeSql($kernel, 'dead_letter_time');
            if ($state === 'dead') {
                $where[] = "state = 'failed' AND " . $deadSql . ' IS NOT NULL';
            } elseif ($state !== null && in_array($state, ['queued', 'running', 'succeeded', 'failed', 'cancelled'], true)) {
                $where[] = 'state = ?';
                $params[] = $state;
            }
            $condition = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_task_run' . $condition, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT public_id, type, payload, state, progress, stage, attempt, error_message, create_time, start_time, finish_time FROM sand_system_task_run' . $condition . ' ORDER BY create_time DESC, id DESC LIMIT ? OFFSET ?',
                array_merge($params, [$pageSize, ($page - 1) * $pageSize]),
            );
            $maxAttempts = function_exists('config') ? config('task.max_attempts', 3) : 3;
            $maxAttempts = is_numeric($maxAttempts) ? max(1, (int) $maxAttempts) : 3;
            $items = [];
            foreach ($rows as $row) {
                $payload = $this->decodeObject($row['payload'] ?? null);
                $items[] = $this->taskRunItem($row, $payload, $maxAttempts);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function taskLogs(Request $request, string $task_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($task_id): array {
            $this->requirePermission($kernel, $request, 'ops:task:index');
            if (!$this->isUuid($task_id)) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::TASK_RUN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TASK_RUN_NOT_FOUND), [], $requestId);
            }
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT l.id, l.task_public_id, l.level, l.message, l.create_time FROM sand_system_task_log l INNER JOIN sand_system_task_run t ON t.public_id = l.task_public_id WHERE l.task_public_id = ? ORDER BY l.create_time, l.id LIMIT 500',
                [$task_id],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'task_id' => OrgSql::str($row['task_public_id'] ?? null),
                    'level' => OrgSql::str($row['level'] ?? null),
                    'message' => OrgSql::str($row['message'] ?? null),
                    'create_time' => OrgSql::time($row['create_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function retryTask(Request $request, string $task_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($task_id): array {
            $this->requirePermission($kernel, $request, 'ops:task:retry');
            if (!$this->isUuid($task_id)) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::TASK_RUN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TASK_RUN_NOT_FOUND), [], $requestId);
            }
            $native = $kernel->connection->getNativeConnection();
            if (!$native instanceof \PDO) {
                throw new \RuntimeException('task store requires pdo');
            }
            $store = new PdoTaskStore($native);
            if (!$store->replayDead($task_id, new \DateTimeImmutable('now', new \DateTimeZone('UTC')))) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::TASK_RUN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TASK_RUN_NOT_FOUND), [], $requestId);
            }
            $row = $kernel->connection->fetchAssociative(
                'SELECT public_id, type, payload, state, progress, stage, attempt, error_message, create_time, start_time, finish_time FROM sand_system_task_run WHERE public_id = ?',
                [$task_id],
            );
            if (!is_array($row)) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::TASK_RUN_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TASK_RUN_NOT_FOUND), [], $requestId);
            }
            $maxAttempts = function_exists('config') ? config('task.max_attempts', 3) : 3;

            return ApiOutcome::ok($this->taskRunItem($row, $this->decodeObject($row['payload'] ?? null), is_numeric($maxAttempts) ? (int) $maxAttempts : 3), $requestId);
        });
    }

    public function opsSchedules(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:task:index');
            [$page, $pageSize] = $this->pageQuery($request);
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_schedule'));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT s.code, s.plugin_code, s.enabled, s.schedule, s.last_run_time, s.last_run_succeeded, s.next_run_time, p.name AS plugin_name FROM sand_system_schedule s LEFT JOIN sand_system_plugin p ON p.code = s.plugin_code ORDER BY s.code LIMIT ? OFFSET ?',
                [$pageSize, ($page - 1) * $pageSize],
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'code' => OrgSql::str($row['code'] ?? null),
                    'name' => ScheduleTitle::of(OrgSql::str($row['code'] ?? null)),
                    'state' => $this->truthy($row['enabled'] ?? null) ? 'enabled' : 'disabled',
                    'schedule_text' => $this->scheduleText(OrgSql::str($row['code'] ?? null), $row['schedule'] ?? null),
                    'next_run_time' => OrgSql::time($row['next_run_time'] ?? null),
                    'last_run_time' => OrgSql::time($row['last_run_time'] ?? null),
                    'last_state' => !isset($row['last_run_succeeded']) ? null : ($this->truthy($row['last_run_succeeded']) ? 'succeeded' : 'failed'),
                ];
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function schedules(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'ops:task:index');
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT s.code, s.plugin_code, s.enabled, s.schedule, s.last_run_time, s.last_run_succeeded, s.next_run_time, p.name AS plugin_name FROM sand_system_schedule s LEFT JOIN sand_system_plugin p ON p.code = s.plugin_code ORDER BY s.code LIMIT 200'
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = [
                    'code' => OrgSql::str($row['code'] ?? null),
                    'name' => ScheduleTitle::of(OrgSql::str($row['code'] ?? null)),
                    'description' => null,
                    'source_label' => is_string($row['plugin_name'] ?? null) ? $row['plugin_name'] : ErrorText::detail('schedule_source_host'),
                    'schedule_text' => $this->scheduleText(OrgSql::str($row['code'] ?? null), $row['schedule'] ?? null),
                    'status' => $this->truthy($row['enabled'] ?? null) ? 'enabled' : 'disabled',
                    'last_run_time' => OrgSql::time($row['last_run_time'] ?? null),
                    'last_run_succeeded' => !isset($row['last_run_succeeded']) ? null : $this->truthy($row['last_run_succeeded']),
                    'next_run_time' => OrgSql::time($row['next_run_time'] ?? null),
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function scheduleRuns(Request $request, string $code): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($code): array {
            $this->requirePermission($kernel, $request, 'ops:task:index');
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, start_time, finish_time, succeeded, error_message FROM sand_system_schedule_run WHERE schedule_code = ? ORDER BY start_time DESC, id DESC LIMIT 50',
                [$code],
            );
            $items = [];
            foreach ($rows as $row) {
                $finished = $row['finish_time'] !== null;
                $succeeded = $this->truthy($row['succeeded'] ?? null);
                $items[] = [
                    'id' => (string) OrgSql::int($row['id'] ?? null),
                    'start_time' => OrgSql::time($row['start_time'] ?? null),
                    'finish_time' => OrgSql::time($row['finish_time'] ?? null),
                    'state' => !$finished ? 'running' : ($succeeded ? 'succeeded' : 'failed'),
                    'stage_text' => !$finished ? ErrorText::detail('schedule_run_running') : ErrorText::detail('schedule_run_succeeded'),
                    'error_text' => is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
                ];
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function serviceMonitor(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:monitor:index');
            $now = (new \DateTimeImmutable())->format(DATE_ATOM);
            $items = [];
            $start = microtime(true);
            try {
                $kernel->connection->fetchOne('SELECT 1');
                $elapsed = (microtime(true) - $start) * 1000;
                $slow = $elapsed > 200;
                $items[] = $this->monitorItem('database', $slow ? 'warning' : 'normal', $slow ? 'monitor_database_slow' : 'monitor_database_ok', 'monitor_none_needed', $now);
            } catch (Throwable) {
                $items[] = $this->monitorItem('database', 'danger', 'monitor_database_bad', 'monitor_database_suggestion_bad', $now);
            }
            $cachePath = function_exists('runtime_path') ? runtime_path('cache') : sys_get_temp_dir();
            $cacheOk = is_dir($cachePath) && is_writable($cachePath);
            $items[] = $this->monitorItem('cache', $cacheOk ? 'normal' : 'danger', $cacheOk ? 'monitor_cache_ok' : 'monitor_cache_bad', $cacheOk ? 'monitor_none_needed' : 'monitor_cache_suggestion_bad', $now);
            try {
                $queued = OrgSql::int($kernel->connection->fetchOne("SELECT COUNT(*) FROM sand_system_task_run WHERE state = 'queued'"));
                $state = $queued > 100 ? 'warning' : 'normal';
                $items[] = [
                    'key' => 'queue',
                    'state' => $state,
                    'summary' => $state === 'warning' ? ErrorText::detail('monitor_queue_warning', ['count' => (string) $queued]) : ErrorText::detail('monitor_queue_ok'),
                    'suggestion' => $state === 'warning' ? ErrorText::detail('monitor_queue_suggestion_warning') : ErrorText::detail('monitor_none_needed'),
                    'checked_time' => $now,
                ];
            } catch (Throwable) {
                $items[] = $this->monitorItem('queue', 'danger', 'monitor_queue_bad', 'monitor_queue_suggestion_warning', $now);
            }
            $free = @disk_free_space('.');
            $total = @disk_total_space('.');
            if (is_numeric($free) && is_numeric($total) && $total > 0) {
                $ratio = $free / $total;
                $state = $ratio < 0.1 ? 'danger' : ($ratio < 0.2 ? 'warning' : 'normal');
                $summary = $state === 'danger' ? 'monitor_storage_danger' : ($state === 'warning' ? 'monitor_storage_warning' : 'monitor_storage_ok');
                $items[] = $this->monitorItem('storage', $state, $summary, $state === 'normal' ? 'monitor_none_needed' : 'monitor_storage_suggestion', $now);
            } else {
                $items[] = $this->monitorItem('storage', 'warning', 'monitor_storage_warning', 'monitor_storage_suggestion', $now);
            }

            return ApiOutcome::ok(['items' => $items], $requestId);
        });
    }

    public function systemConfigs(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:config:index');
            [$page, $pageSize] = $this->pageQuery($request);
            [$scopeSql, $params] = $this->configVisibility($this->queryString($request, 'scope'));
            $keyword = $this->queryString($request, 'keyword');
            if ($keyword !== null) {
                $scopeSql .= ' AND config_key LIKE ?';
                $params[] = '%' . str_replace(['%', '_'], ['\%', '\_'], $keyword) . '%';
            }
            $total = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_config_value WHERE delete_time IS NULL' . $scopeSql, $params));
            $rows = $kernel->connection->fetchAllAssociative(
                'SELECT id, scope, owner_key, config_key, value_text, create_time, update_time FROM sand_system_config_value WHERE delete_time IS NULL' . $scopeSql . ' ORDER BY scope, owner_key, config_key LIMIT ? OFFSET ?',
                array_merge($params, [$pageSize, ($page - 1) * $pageSize]),
            );
            $items = [];
            foreach ($rows as $row) {
                $items[] = $this->configItem($row);
            }

            return ApiOutcome::ok(['items' => $items, 'total' => $total, 'page' => $page, 'page_size' => $pageSize], $requestId);
        });
    }

    public function systemConfigShow(Request $request, string $config_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($config_id): array {
            $this->requirePermission($kernel, $request, 'system:config:index');
            $row = $this->visibleConfig($kernel, $config_id);
            if ($row === null) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
            }

            return ApiOutcome::ok($this->configItem($row), $requestId);
        });
    }

    public function systemConfigStore(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $actor = $this->requirePermission($kernel, $request, 'system:config:create');
            $body = RequestBody::parse($request);
            [$scope, $owner] = $this->configOwner($body['scope'] ?? 'org', $actor);
            $key = $this->configKey($body['config_key'] ?? null);
            $value = is_string($body['value_text'] ?? null) ? $body['value_text'] : '';
            if (mb_strlen($value) > 8192) {
                throw OrgException::invalid(['value_text' => [ErrorText::detail('field_invalid')]]);
            }
            $id = $kernel->connection->transactional(function () use ($kernel, $scope, $owner, $key, $value): int {
                $existing = $kernel->connection->fetchAssociative(
                    'SELECT id FROM sand_system_config_value WHERE scope = ? AND owner_key = ? AND config_key = ?',
                    [$scope, $owner, $key],
                );
                if (is_array($existing)) {
                    $id = OrgSql::int($existing['id'] ?? null);
                    $kernel->connection->executeStatement(
                        'UPDATE sand_system_config_value SET value_text = ?, delete_time = NULL, update_time = CURRENT_TIMESTAMP WHERE id = ?',
                        [$value, $id],
                    );
                } else {
                    $inserted = SqlDialect::fromConnection($kernel->connection)->insertAndReturn(
                        $kernel->connection,
                        'INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text) VALUES (:scope, :owner, :key, :value)',
                        ['scope' => $scope, 'owner' => $owner, 'key' => $key, 'value' => $value],
                        'sand_system_config_value',
                        ['id'],
                    );
                    $id = OrgSql::int($inserted['id'] ?? null);
                }
                $this->writeConfigEvent($kernel, $scope, $owner, $key, 'write');

                return $id;
            });
            $row = $kernel->connection->fetchAssociative('SELECT id, scope, owner_key, config_key, value_text, create_time, update_time FROM sand_system_config_value WHERE id = ?', [$id]);

            return ApiOutcome::ok(is_array($row) ? $this->configItem($row) : [], $requestId);
        });
    }

    public function systemConfigUpdate(Request $request, string $config_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($config_id): array {
            $actor = $this->requirePermission($kernel, $request, 'system:config:update');
            $row = $this->visibleConfig($kernel, $config_id);
            if ($row === null) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
            }
            if (OrgSql::str($row['scope'] ?? null) === 'platform') {
                $this->requirePlatformConfigWrite($actor);
            }
            $body = RequestBody::parse($request);
            $value = is_string($body['value_text'] ?? null) ? $body['value_text'] : '';
            $base = $this->configBaseVersion($kernel, $body['base_version'] ?? null);
            $updated = $kernel->connection->executeStatement(
                'UPDATE sand_system_config_value SET value_text = ?, update_time = CURRENT_TIMESTAMP WHERE id = ? AND delete_time IS NULL AND update_time = ?',
                [$value, OrgSql::int($row['id'] ?? null), $base],
            );
            if ($updated !== 1) {
                throw OrgException::stale();
            }
            $this->writeConfigEvent($kernel, OrgSql::str($row['scope'] ?? null), OrgSql::str($row['owner_key'] ?? null), OrgSql::str($row['config_key'] ?? null), 'write');
            $fresh = $kernel->connection->fetchAssociative('SELECT id, scope, owner_key, config_key, value_text, create_time, update_time FROM sand_system_config_value WHERE id = ?', [OrgSql::int($row['id'] ?? null)]);

            return ApiOutcome::ok(is_array($fresh) ? $this->configItem($fresh) : [], $requestId);
        });
    }

    public function systemConfigDestroy(Request $request, string $config_id): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId) use ($config_id): array {
            $actor = $this->requirePermission($kernel, $request, 'system:config:delete');
            $row = $this->visibleConfig($kernel, $config_id);
            if ($row === null) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::NOT_FOUND), [], $requestId);
            }
            if (OrgSql::str($row['scope'] ?? null) === 'platform') {
                $this->requirePlatformConfigWrite($actor);
            }
            $kernel->connection->executeStatement(
                'UPDATE sand_system_config_value SET delete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE id = ? AND delete_time IS NULL',
                [OrgSql::int($row['id'] ?? null)],
            );
            $this->writeConfigEvent($kernel, OrgSql::str($row['scope'] ?? null), OrgSql::str($row['owner_key'] ?? null), OrgSql::str($row['config_key'] ?? null), 'remove');

            return ApiOutcome::ok(new \stdClass(), $requestId);
        });
    }

    public function appearance(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:settings:index');

            return ApiOutcome::ok($this->appearancePayload($kernel), $requestId);
        });
    }

    public function saveAppearance(Request $request): Response
    {
        return $this->run($request, function (BizKernel $kernel, Request $request, string $requestId): array {
            $this->requirePermission($kernel, $request, 'system:settings:update');
            $body = RequestBody::parse($request);
            $systemName = is_string($body['system_name'] ?? null) ? trim($body['system_name']) : '';
            $welcome = is_string($body['welcome_message'] ?? null) ? trim($body['welcome_message']) : '';
            $logo = $body['logo_file_id'] ?? null;
            if ($systemName === '' || mb_strlen($systemName) > 30 || mb_strlen($welcome) > 100) {
                throw OrgException::invalid(['system_name' => [ErrorText::detail('field_invalid')]]);
            }
            if ($logo !== null && (!is_string($logo) || preg_match('/^\d+$/', $logo) !== 1)) {
                throw OrgException::invalid(['logo_file_id' => [ErrorText::detail('file_id_invalid')]]);
            }
            if (is_string($logo)) {
                $exists = OrgSql::int($kernel->connection->fetchOne('SELECT COUNT(*) FROM sand_system_file WHERE id = ? AND delete_time IS NULL', [(int) $logo])) === 1;
                if (!$exists) {
                    throw OrgException::invalid(['logo_file_id' => [ErrorText::detail('file_id_invalid')]]);
                }
            }
            $kernel->connection->transactional(function () use ($kernel, $systemName, $welcome, $logo): void {
                $this->writeConfig($kernel, 'appearance.system_name', $systemName);
                $this->writeConfig($kernel, 'appearance.welcome_message', $welcome);
                $this->writeConfig($kernel, 'appearance.logo_file_id', $logo ?? '');
            });

            return ApiOutcome::ok($this->appearancePayload($kernel), $requestId);
        });
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function taskRunItem(array $row, array $payload, int $maxAttempts): array
    {
        $queue = $payload['__queue'] ?? null;

        return [
            'id' => OrgSql::str($row['public_id'] ?? null),
            'type' => OrgSql::str($row['type'] ?? null),
            'state' => OrgSql::str($row['state'] ?? null),
            'progress' => is_numeric($row['progress'] ?? null) ? (int) $row['progress'] : null,
            'stage' => is_string($row['stage'] ?? null) ? $row['stage'] : null,
            'attempt' => OrgSql::int($row['attempt'] ?? null),
            'max_attempts' => $maxAttempts,
            'available_time' => is_array($queue) && is_string($queue['available_time'] ?? null) ? $this->isoTime($queue['available_time']) : null,
            'dead_letter_time' => is_array($queue) && is_string($queue['dead_letter_time'] ?? null) ? $this->isoTime($queue['dead_letter_time']) : null,
            'error_message' => is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
            'create_time' => OrgSql::time($row['create_time'] ?? null),
            'start_time' => OrgSql::time($row['start_time'] ?? null),
            'finish_time' => OrgSql::time($row['finish_time'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function decodeObject(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            if (!is_array($raw) || array_is_list($raw)) {
                return [];
            }
            $decoded = $raw;
        } else {
            $decoded = json_decode($raw, true);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function payloadTimeSql(BizKernel $kernel, string $key): string
    {
        if (SqlDialect::fromConnection($kernel->connection)->isPostgresql()) {
            return "payload #>> '{__queue," . $key . "}'";
        }

        return 'JSON_UNQUOTE(JSON_EXTRACT(payload, \'$.\\"__queue\\".' . $key . '\'))';
    }

    private function scheduleText(string $code, mixed $raw): string
    {
        $data = $this->decodeObject($raw);
        if ($data === []) {
            return match ($code) {
                'host.log-cleanup' => ErrorText::detail('schedule_daily_text', ['time' => '03:10']),
                'host.message-cleanup' => ErrorText::detail('schedule_daily_text', ['time' => '03:20']),
                default => ErrorText::detail('schedule_default_text'),
            };
        }
        $freq = is_string($data['freq'] ?? null) ? $data['freq'] : '';
        $time = is_string($data['time'] ?? null) ? $data['time'] : '00:00';
        if ($freq === 'interval' && is_numeric($data['interval'] ?? null)) {
            return ErrorText::detail('schedule_every_minutes', ['minutes' => (string) (int) $data['interval']]);
        }
        if ($freq === 'hourly') {
            return ErrorText::detail('schedule_hourly_text', ['minute' => substr($time, 3, 2)]);
        }
        if ($freq === 'daily') {
            return ErrorText::detail('schedule_daily_text', ['time' => $time]);
        }
        if ($freq === 'weekly' && is_numeric($data['weekday'] ?? null)) {
            $weekday = (string) min(7, max(1, (int) $data['weekday']));
            return ErrorText::detail('schedule_weekly_text', ['weekday' => ErrorText::detail('schedule_weekday_' . $weekday), 'time' => $time]);
        }
        if ($freq === 'monthly' && is_numeric($data['monthday'] ?? null)) {
            return ErrorText::detail('schedule_monthly_text', ['day' => (string) (int) $data['monthday'], 'time' => $time]);
        }
        if ($freq === 'once' && is_string($data['once_at'] ?? null)) {
            return ErrorText::detail('schedule_once_text', ['time' => $data['once_at']]);
        }
        if ($freq === 'cron' && is_string($data['cron'] ?? null)) {
            return ErrorText::detail('schedule_cron_text', ['cron' => $data['cron']]);
        }

        return ErrorText::detail('schedule_default_text');
    }

    /** @return array{key: string, state: string, summary: string, suggestion: string, checked_time: string} */
    private function monitorItem(string $key, string $state, string $summaryKey, string $suggestionKey, string $time): array
    {
        return ['key' => $key, 'state' => $state, 'summary' => ErrorText::detail($summaryKey), 'suggestion' => ErrorText::detail($suggestionKey), 'checked_time' => $time];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function configItem(array $row): array
    {
        return [
            'id' => (string) OrgSql::int($row['id'] ?? null),
            'scope' => OrgSql::str($row['scope'] ?? null),
            'owner_key' => OrgSql::str($row['owner_key'] ?? null),
            'config_key' => OrgSql::str($row['config_key'] ?? null),
            'value_text' => OrgSql::str($row['value_text'] ?? null),
            'create_time' => OrgSql::time($row['create_time'] ?? null),
            'update_time' => OrgSql::time($row['update_time'] ?? null),
        ];
    }

    /** @return array{0: string, 1: list<string>} */
    private function configVisibility(?string $scope): array
    {
        $orgKey = (new OrgContextStore())->requireCurrent()->org()->shardKey();
        if ($scope === 'platform') {
            return [" AND scope = 'platform' AND owner_key = 'platform'", []];
        }
        if ($scope === 'org') {
            return [" AND scope = 'org' AND owner_key = ?", [$orgKey]];
        }
        if ($scope !== null && $scope !== '') {
            throw OrgException::invalid(['scope' => [ErrorText::detail('field_invalid')]]);
        }

        return [" AND ((scope = 'platform' AND owner_key = 'platform') OR (scope = 'org' AND owner_key = ?))", [$orgKey]];
    }

    /** @return array{0: string, 1: string} */
    private function configOwner(mixed $rawScope, OrgActor $actor): array
    {
        $scope = is_string($rawScope) ? $rawScope : 'org';
        if ($scope !== 'org' && $scope !== 'platform') {
            throw OrgException::invalid(['scope' => [ErrorText::detail('field_invalid')]]);
        }
        if ($scope === 'platform') {
            $this->requirePlatformConfigWrite($actor);

            return ['platform', 'platform'];
        }

        return ['org', (new OrgContextStore())->requireCurrent()->org()->shardKey()];
    }

    private function requirePlatformConfigWrite(OrgActor $actor): void
    {
        if (!$actor->isSuper && !$actor->can('system:config:platform:update')) {
            throw OrgException::denied();
        }
    }

    private function configKey(mixed $raw): string
    {
        if (!is_string($raw) || preg_match('/\A[a-z][a-z0-9_]*(?:[.-][a-z0-9_]+){0,5}\z/', $raw) !== 1 || strlen($raw) > 128) {
            throw OrgException::invalid(['config_key' => [ErrorText::detail('field_invalid')]]);
        }

        return $raw;
    }

    /** @return array<string, mixed>|null */
    private function visibleConfig(BizKernel $kernel, string $configId): ?array
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $configId) !== 1) {
            return null;
        }
        [$scopeSql, $params] = $this->configVisibility(null);
        $row = $kernel->connection->fetchAssociative(
            'SELECT id, scope, owner_key, config_key, value_text, create_time, update_time FROM sand_system_config_value WHERE id = ? AND delete_time IS NULL' . $scopeSql,
            array_merge([(int) $configId], $params),
        );

        return is_array($row) ? $row : null;
    }

    private function configBaseVersion(BizKernel $kernel, mixed $raw): string
    {
        if (!is_string($raw) || trim($raw) === '') {
            throw OrgException::stale();
        }
        try {
            $time = new \DateTimeImmutable($raw);
        } catch (\Exception) {
            throw OrgException::stale();
        }

        return SqlDialect::fromConnection($kernel->connection)->formatTime($time);
    }

    private function writeConfigEvent(BizKernel $kernel, string $scope, string $owner, string $key, string $action): void
    {
        $kernel->connection->executeStatement(
            'INSERT INTO sand_system_config_event (scope, owner_key, config_key, action) VALUES (?, ?, ?, ?)',
            [$scope, $owner, $key, $action],
        );
    }

    /** @return array<string, mixed> */
    private function appearancePayload(BizKernel $kernel): array
    {
        $values = [];
        $rows = $kernel->connection->fetchAllAssociative(
            "SELECT config_key, value_text, update_time FROM sand_system_config_value WHERE scope = 'platform' AND owner_key = 'platform' AND delete_time IS NULL AND config_key IN ('appearance.system_name', 'appearance.welcome_message', 'appearance.logo_file_id')"
        );
        $update = null;
        foreach ($rows as $row) {
            $key = OrgSql::str($row['config_key'] ?? null);
            $values[$key] = OrgSql::str($row['value_text'] ?? null);
            $time = OrgSql::time($row['update_time'] ?? null);
            if ($time !== null && ($update === null || $time > $update)) {
                $update = $time;
            }
        }
        $logo = $values['appearance.logo_file_id'] ?? '';

        return [
            'logo_file_id' => $logo !== '' ? $logo : null,
            'logo_url' => $logo !== '' ? '/api/admin/v1/files/' . rawurlencode($logo) . '/download' : null,
            'system_name' => ($values['appearance.system_name'] ?? '') !== '' ? $values['appearance.system_name'] : 'SandAdmin',
            'welcome_message' => $values['appearance.welcome_message'] ?? '',
            'update_time' => $update ?? (new \DateTimeImmutable())->format(DATE_ATOM),
        ];
    }

    private function writeConfig(BizKernel $kernel, string $key, string $value): void
    {
        if (SqlDialect::fromConnection($kernel->connection)->isMysql()) {
            $kernel->connection->executeStatement(
                "INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text) VALUES ('platform', 'platform', ?, ?) AS new ON DUPLICATE KEY UPDATE value_text = new.value_text, update_time = CURRENT_TIMESTAMP, delete_time = NULL",
                [$key, $value],
            );

            return;
        }
        $kernel->connection->executeStatement(
            "INSERT INTO sand_system_config_value (scope, owner_key, config_key, value_text) VALUES ('platform', 'platform', ?, ?) ON CONFLICT (scope, owner_key, config_key) DO UPDATE SET value_text = EXCLUDED.value_text, update_time = CURRENT_TIMESTAMP, delete_time = NULL",
            [$key, $value],
        );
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

    private function queryString(Request $request, string $key): ?string
    {
        $value = $request->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) === 1;
    }

    private function isoTime(string $value): ?string
    {
        try {
            return (new \DateTimeImmutable($value))->format(DATE_ATOM);
        } catch (\Exception) {
            return null;
        }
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
            error_log('OpsController 异常 ' . $error::class . ': ' . $error->getMessage());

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
