<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 青岛沙盒创意网络科技有限公司
 * SPDX-License-Identifier: MIT
 */

namespace Sandadmin\Schedule;

use PDO;
use PDOStatement;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * sand_system_schedule / sand_system_schedule_run 的 PDO 存储。
 * 一次调度认领用 SELECT ... FOR UPDATE SKIP LOCKED 持行锁，handler 执行期间
 * 事务保持打开；崩溃回滚后 next_run_time 不变，由其他 worker 接管，保证不丢触发。
 */
final class PdoScheduleStore implements ScheduleStore
{
    private const SCHEDULE_TABLE = 'sand_system_schedule';
    private const RUN_TABLE = 'sand_system_schedule_run';

    private readonly SqlDialect $dialect;

    private ?string $activeToken = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ScheduleDefinitionSource $definitions = new MappedScheduleSource([]),
    ) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    public function dueEntries(\DateTimeImmutable $now): array
    {
        $statement = $this->prepare(
            'SELECT s.code, s.plugin_code, s.enabled, s.schedule, s.next_run_time
             FROM ' . self::SCHEDULE_TABLE . ' s
             LEFT JOIN sand_system_plugin p ON p.code = s.plugin_code
             WHERE s.enabled = TRUE
               AND s.suspend_time IS NULL
               AND ((s.next_run_time IS NULL AND s.last_run_time IS NULL) OR s.next_run_time <= :now)
               AND (s.plugin_code IS NULL OR p.state = :plugin_state)
             ORDER BY s.next_run_time, s.code'
        );
        $statement->bindValue(':now', $this->dialect->formatTime($now));
        $statement->bindValue(':plugin_state', 'installed');
        $statement->execute();
        $entries = [];
        foreach ($this->rows($statement) as $row) {
            $entries[] = $this->entry($row);
        }

        return $entries;
    }

    public function beginClaim(string $code, \DateTimeImmutable $now): ?ScheduleClaimedRun
    {
        if ($this->activeToken !== null) {
            throw new InvalidScheduleException('同一调度存储不能嵌套认领');
        }
        $this->pdo->beginTransaction();
        try {
            $statement = $this->prepare(
                'SELECT code, plugin_code, enabled, schedule, next_run_time, last_run_time, suspend_time
                 FROM ' . self::SCHEDULE_TABLE . '
                 WHERE code = :code
                 FOR UPDATE SKIP LOCKED'
            );
            $statement->bindValue(':code', $code);
            $statement->execute();
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $this->pdo->rollBack();

                return null;
            }
            if (self::timeValue($row['suspend_time'] ?? null) !== null || !$this->pluginInstalled($row['plugin_code'] ?? null)) {
                $this->pdo->rollBack();

                return null;
            }
            $entry = $this->entry($row);
            // next_run_time 为空且已评估过（last_run_time 非空）是完结终态：
            // 一次性任务已经结束，不再参与轮询。
            $terminal = $entry->nextRunTime === null && self::timeValue($row['last_run_time'] ?? null) !== null;
            if (!$entry->enabled || $terminal || ($entry->nextRunTime !== null && $entry->nextRunTime > $now)) {
                $this->pdo->rollBack();

                return null;
            }
            $token = bin2hex(random_bytes(16));
            $this->activeToken = $token;

            return new ScheduleClaimedRun($entry, $token);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function startRun(ScheduleClaimedRun $claim, string $trigger, \DateTimeImmutable $startTime): int
    {
        $this->assertActive($claim);
        if (!in_array($trigger, ['schedule', 'manual'], true)) {
            throw new InvalidScheduleException('调度触发类型不正确');
        }
        $triggerSql = $this->dialect->identifier('trigger');
        $sql = 'INSERT INTO ' . self::RUN_TABLE . ' (schedule_code, ' . $triggerSql . ', start_time)
                VALUES (:schedule_code, :trigger, :start_time)';
        if ($this->dialect->isPostgresql()) {
            $sql .= ' RETURNING id';
        }
        $statement = $this->prepare($sql);
        $statement->bindValue(':schedule_code', $claim->entry->code);
        $statement->bindValue(':trigger', $trigger);
        $statement->bindValue(':start_time', $this->dialect->formatTime($startTime));
        $statement->execute();
        if ($this->dialect->isPostgresql()) {
            $id = $statement->fetchColumn();
        } else {
            $id = $this->pdo->lastInsertId();
        }
        if (!is_numeric($id) || (int) $id < 1) {
            throw new InvalidScheduleException('调度执行记录编号不正确');
        }

        return (int) $id;
    }

    public function finishRun(
        ScheduleClaimedRun $claim,
        int $runId,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void {
        $this->assertActive($claim);
        $statement = $this->prepare(
            'UPDATE ' . self::RUN_TABLE . '
             SET finish_time = :finish_time, succeeded = :succeeded,
                 error_code = :error_code, error_message = :error_message
             WHERE id = :id AND schedule_code = :schedule_code AND finish_time IS NULL'
        );
        $statement->bindValue(':finish_time', $this->dialect->formatTime($finishTime));
        $statement->bindValue(':succeeded', $succeeded, PDO::PARAM_BOOL);
        $statement->bindValue(':error_code', $errorCode);
        $statement->bindValue(':error_message', $errorMessage);
        $statement->bindValue(':id', $runId, PDO::PARAM_INT);
        $statement->bindValue(':schedule_code', $claim->entry->code);
        $statement->execute();
        if ($statement->rowCount() !== 1) {
            throw new InvalidScheduleException('调度执行记录回写失败');
        }
    }

    public function completeClaim(
        ScheduleClaimedRun $claim,
        ?\DateTimeImmutable $nextRunTime,
        ?bool $lastSucceeded,
        \DateTimeImmutable $now,
    ): void {
        $this->assertActive($claim);
        try {
            if ($lastSucceeded === null && $nextRunTime !== null) {
                $statement = $this->prepare(
                    'UPDATE ' . self::SCHEDULE_TABLE . '
                     SET next_run_time = :next_run_time, update_time = :update_time
                     WHERE code = :code'
                );
            } elseif ($lastSucceeded === null) {
                // 没有下次触发又没有执行记录时（跳过的单次任务、过期初始化），
                // 把完结评估时间写进 last_run_time 作为终态标记；
                // 否则行会一直被当作“未初始化”反复空扫，挤占轮询批次。
                $statement = $this->prepare(
                    'UPDATE ' . self::SCHEDULE_TABLE . '
                     SET next_run_time = :next_run_time, last_run_time = :last_run_time,
                         update_time = :update_time
                     WHERE code = :code'
                );
                $statement->bindValue(':last_run_time', $this->dialect->formatTime($now));
            } else {
                $statement = $this->prepare(
                    'UPDATE ' . self::SCHEDULE_TABLE . '
                     SET next_run_time = :next_run_time, last_run_time = :last_run_time,
                         last_run_succeeded = :last_succeeded, update_time = :update_time
                     WHERE code = :code'
                );
                $statement->bindValue(':last_run_time', $this->dialect->formatTime($now));
                $statement->bindValue(':last_succeeded', $lastSucceeded, PDO::PARAM_BOOL);
            }
            $statement->bindValue(':next_run_time', $nextRunTime === null ? null : $this->dialect->formatTime($nextRunTime));
            $statement->bindValue(':update_time', $this->dialect->formatTime($now));
            $statement->bindValue(':code', $claim->entry->code);
            $statement->execute();
            if ($statement->rowCount() !== 1) {
                throw new InvalidScheduleException('调度状态回写失败');
            }
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        } finally {
            $this->activeToken = null;
        }
    }

    public function abortClaim(ScheduleClaimedRun $claim): void
    {
        if ($this->activeToken === $claim->claimToken && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->activeToken = null;
    }

    /** @param array<string, mixed> $row */
    private function entry(array $row): ScheduleEntry
    {
        $code = self::stringValue($row['code'] ?? null, '调度编码');
        $pluginCode = $row['plugin_code'] ?? null;
        $rawSchedule = $row['schedule'] ?? null;
        $spec = null;
        if (is_string($rawSchedule) && trim($rawSchedule) !== '') {
            $decoded = json_decode($rawSchedule, true);
            if (!is_array($decoded)) {
                throw new InvalidScheduleException('调度时间覆盖不是合法 JSON');
            }
            $spec = ScheduleSpec::fromArray($decoded);
        }
        $spec ??= $this->definitions->definitionFor($code);
        if (!$spec instanceof ScheduleSpec) {
            throw new InvalidScheduleException('调度缺少默认时间定义: ' . $code);
        }

        return new ScheduleEntry(
            code: $code,
            pluginCode: is_string($pluginCode) ? $pluginCode : null,
            enabled: self::boolValue($row['enabled'] ?? null),
            spec: $spec,
            nextRunTime: self::timeValue($row['next_run_time'] ?? null),
        );
    }

    private function pluginInstalled(mixed $pluginCode): bool
    {
        if ($pluginCode === null) {
            return true;
        }
        if (!is_string($pluginCode) || $pluginCode === '') {
            return false;
        }
        $statement = $this->prepare('SELECT state FROM sand_system_plugin WHERE code = :code');
        $statement->execute(['code' => $pluginCode]);
        $state = $statement->fetchColumn();

        return $state === 'installed';
    }

    private function assertActive(ScheduleClaimedRun $claim): void
    {
        if ($this->activeToken !== $claim->claimToken || !$this->pdo->inTransaction()) {
            throw new InvalidScheduleException('调度认领事务已失效');
        }
    }

    /**
     * fetchAll(FETCH_ASSOC) 的行统一收敛为 array<string,mixed>。
     *
     * @return list<array<string, mixed>>
     */
    private function rows(PDOStatement $statement): array
    {
        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                throw new InvalidScheduleException('调度记录格式不正确');
            }
            $normalized = [];
            foreach ($row as $key => $value) {
                if (!is_string($key)) {
                    throw new InvalidScheduleException('调度记录字段名不正确');
                }
                $normalized[$key] = $value;
            }
            $rows[] = $normalized;
        }

        return $rows;
    }

    private function prepare(string $sql): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if (!$statement instanceof PDOStatement) {
            throw new InvalidScheduleException('调度存储 SQL 预编译失败');
        }

        return $statement;
    }

    private static function stringValue(mixed $value, string $label): string
    {
        if (!is_string($value) || $value === '') {
            throw new InvalidScheduleException($label . '必须是非空字符串');
        }

        return $value;
    }

    private static function boolValue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function timeValue(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            $time = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception $exception) {
            throw new InvalidScheduleException('调度时间字段不正确', 0, $exception);
        }

        return $time->setTimezone(new \DateTimeZone('UTC'));
    }
}
