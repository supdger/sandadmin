<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Plugin\ExtensionCatalog;
use Sandadmin\Domain\Plugin\ExtensionKind;
use Sandadmin\Domain\Plugin\InvalidExtensionException;
use Sandadmin\Domain\Plugin\ScheduleOverride;
use Sandadmin\Domain\Plugin\ScheduleTitle;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Schedule\InvalidScheduleException;
use Sandadmin\Schedule\ScheduleCatalog;
use Sandadmin\Schedule\ScheduleSpec;
use Sandadmin\Task\Clock;
use Sandadmin\Task\SystemClock;

/**
 * 定时任务覆盖写。时间结构不合法时返回 422 TASK_SCHEDULE_INVALID（J11），
 * 不落库。库里没有这个任务编码时返回 404。
 */
final class ScheduleHttp
{
    private readonly Clock $clock;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?ExtensionCatalog $catalog = null,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function update(string $code, array $body, string $requestId): array
    {
        if ($code === '' || strlen($code) > 128) {
            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['code' => [ErrorText::detail('schedule_code_invalid')]], $requestId);
        }
        try {
            $override = ScheduleOverride::fromArray($body);
        } catch (InvalidExtensionException $error) {
            $fields = $error->fields;
            foreach (array_keys($fields) as $field) {
                if ($field === 'schedule' || str_starts_with($field, 'schedule.')) {
                    return ApiOutcome::fail(422, ErrorCodeRegistry::TASK_SCHEDULE_INVALID, ErrorText::forCode(ErrorCodeRegistry::TASK_SCHEDULE_INVALID), ['schedule' => [ErrorText::forCode(ErrorCodeRegistry::TASK_SCHEDULE_INVALID)]], $requestId);
                }
            }

            return ApiOutcome::fail(422, ErrorCodeRegistry::VALIDATION_FAILED, ErrorText::forCode(ErrorCodeRegistry::VALIDATION_FAILED), ['status' => [ErrorText::detail('status_invalid')]], $requestId);
        }
        $dialect = $this->resolveDialect();

        return $this->connection->transactional(function () use ($code, $body, $override, $requestId, $dialect): array {
            // 比较当前定义和写入 next_run_time 必须住在同一条行锁里。否则两个管理员并发
            // 保存时，后提交的一方可能沿用另一方刚算出的触发点，把 interval 的相位永久挪错。
            $found = $this->connection->fetchAssociative(
                'SELECT code, plugin_code, enabled, schedule, last_run_time, last_run_succeeded, next_run_time FROM sand_system_schedule WHERE code = ? FOR UPDATE',
                [$code],
            );
            if ($found === false) {
                return ApiOutcome::fail(404, ErrorCodeRegistry::TASK_NOT_FOUND, ErrorText::forCode(ErrorCodeRegistry::TASK_NOT_FOUND), [], $requestId);
            }
            if ($override->enabled !== null) {
                $this->connection->executeStatement(
                    'UPDATE sand_system_schedule SET enabled = :enabled, update_time = CURRENT_TIMESTAMP WHERE code = :code',
                    ['enabled' => $dialect->booleanValue($override->enabled), 'code' => $code],
                    ['enabled' => ParameterType::BOOLEAN],
                );
            }
            if (array_key_exists('schedule', $body)) {
                $params = ['code' => $code];
                $scheduleSql = 'schedule = NULL';
                if ($override->schedule !== null) {
                    $encoded = json_encode($override->schedule, JSON_UNESCAPED_UNICODE);
                    $scheduleSql = 'schedule = ' . $dialect->jsonParameter(':schedule');
                    $params['schedule'] = is_string($encoded) ? $encoded : '{}';
                }
                $spec = $override->schedule !== null
                    ? ScheduleSpec::fromArray($override->schedule->jsonSerialize())
                    : $this->defaultSpec($code, $found['plugin_code'] ?? null);
                $currentSpec = $this->resolveSpec($code, $found['plugin_code'] ?? null, $found['schedule'] ?? null);
                if ($spec instanceof ScheduleSpec
                    && !($currentSpec instanceof ScheduleSpec && $currentSpec->matchesTimeDefinition($spec))) {
                    // 时间定义改变后，旧定义算出的触发点立即作废；schedule 与新
                    // next_run_time 必须在同一条 UPDATE 里落地，避免中间态被 worker 读到。
                    // 重复保存同一个定义则不改 next_run_time，否则 interval 会把当前 pending
                    // occurrence 顺延一个完整周期，本来该执行的一次永远跳过。
                    $nextRunTime = $spec->nextAfter($this->clock->now());
                    $scheduleSql .= ', next_run_time = :next_run_time';
                    $params['next_run_time'] = $nextRunTime === null ? null : $dialect->formatTime($nextRunTime);
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_schedule SET ' . $scheduleSql . ', update_time = CURRENT_TIMESTAMP WHERE code = :code',
                    $params,
                );
            }
            $row = $this->connection->fetchAssociative('SELECT code, plugin_code, enabled, schedule, last_run_time, last_run_succeeded, next_run_time FROM sand_system_schedule WHERE code = ?', [$code]);
            if ($row === false) {
                throw OrgException::invalid([]);
            }

            return ApiOutcome::ok($this->item($row), $requestId);
        });
    }

    private function resolveSpec(string $code, mixed $pluginCode, mixed $stored): ?ScheduleSpec
    {
        if ($stored === null) {
            return $this->defaultSpec($code, $pluginCode);
        }
        $data = null;
        if (is_string($stored) && $stored !== '') {
            $decoded = json_decode($stored, true);
            $data = is_array($decoded) ? $decoded : null;
        } elseif (is_array($stored)) {
            $data = $stored;
        }
        if ($data === null) {
            return null;
        }
        try {
            return ScheduleSpec::fromArray($data);
        } catch (InvalidScheduleException) {
            return null;
        }
    }

    private function defaultSpec(string $code, mixed $pluginCode): ?ScheduleSpec
    {
        if ($pluginCode === null) {
            return ScheduleCatalog::hostDefinitions()[$code] ?? null;
        }
        if (!is_string($pluginCode) || $pluginCode === '' || $this->catalog === null) {
            return null;
        }
        $prefix = $pluginCode . '.';
        if (!str_starts_with($code, $prefix)) {
            return null;
        }
        $key = substr($code, strlen($prefix));
        $plugin = $this->catalog->plugin($pluginCode);
        if ($plugin === null) {
            return null;
        }
        foreach ($plugin->extensions as $draft) {
            if ($draft->kind === ExtensionKind::CronTask
                && $draft->key === $key
                && $draft->schedule !== null) {
                return ScheduleSpec::fromArray($draft->schedule->jsonSerialize());
            }
        }

        return null;
    }

    private function resolveDialect(): SqlDialect
    {
        return SqlDialect::fromConnection($this->connection);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function item(array $row): array
    {
        $enabled = ($row['enabled'] ?? null) === true || ($row['enabled'] ?? null) === 't' || ($row['enabled'] ?? null) === 1 || ($row['enabled'] ?? null) === '1';
        $raw = $row['schedule'] ?? null;
        $schedule = null;
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $schedule = is_array($decoded) ? $decoded : null;
        } elseif (is_array($raw)) {
            $schedule = $raw;
        }
        $plugin = $row['plugin_code'] ?? null;
        $code = is_string($row['code'] ?? null) ? $row['code'] : '';

        return [
            'code' => $code,
            'name' => ScheduleTitle::of($code, $this->catalog),
            'description' => null,
            'source_label' => $plugin === null ? '宿主' : (is_string($plugin) ? $plugin : null),
            'is_critical' => false,
            'plugin_code' => is_string($plugin) ? $plugin : null,
            'schedule' => $schedule,
            'status' => $enabled ? 'enabled' : 'disabled',
            'schedule_locked' => false,
            'last_run_time' => null,
            'last_run_succeeded' => null,
            'next_run_time' => null,
        ];
    }
}
