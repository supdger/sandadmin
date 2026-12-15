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
 * 认领只在一个短事务内完成：锁定调度行、写入或接管执行实例、推进 next_run_time
 * 后马上提交；业务 handler 永远不在这条事务里执行。结果回写认 claim_token
 * 与未过期租约，旧持有人晚到写不进门。
 */
final class PdoScheduleStore implements ScheduleStore
{
    private const SCHEDULE_TABLE = 'sand_system_schedule';
    private const RUN_TABLE = 'sand_system_schedule_run';

    private readonly SqlDialect $dialect;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ScheduleDefinitionSource $definitions = new MappedScheduleSource([]),
    ) {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    /**
     * 宿主内置调度定义在代码中，数据库行只是启停与时间覆盖状态；
     * 迁移不写种子数据，调度运行时装配时幂等补齐缺失行。
     *
     * @param list<string> $codes
     */
    public function ensureSchedules(array $codes): void
    {
        if ($codes === []) {
            return;
        }
        /** @var array<string, bool> $ensured */
        static $ensured = [];
        $key = spl_object_id($this->pdo) . ':' . implode(',', $codes);
        if (isset($ensured[$key])) {
            return;
        }
        $mysql = $this->dialect->isMysql();
        $sql = $mysql
            ? 'INSERT IGNORE INTO ' . self::SCHEDULE_TABLE . ' (code, plugin_code, enabled, schedule, next_run_time) VALUES (:code, NULL, :enabled, NULL, NULL)'
            : 'INSERT INTO ' . self::SCHEDULE_TABLE . ' (code, plugin_code, enabled, schedule, next_run_time) VALUES (:code, NULL, :enabled, NULL, NULL) ON CONFLICT (code) DO NOTHING';
        foreach ($codes as $code) {
            $statement = $this->prepare($sql);
            $statement->execute([
                'code' => $code,
                'enabled' => $this->dialect->booleanValue(true),
            ]);
        }
        $ensured[$key] = true;
    }

    public function dueEntries(\DateTimeImmutable $now, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }
        $statement = $this->prepare(
            'SELECT s.code, s.plugin_code, s.enabled, s.schedule, s.next_run_time
             FROM ' . self::SCHEDULE_TABLE . ' s
             LEFT JOIN sand_system_plugin p ON p.code = s.plugin_code
             WHERE s.enabled = TRUE
               AND s.suspend_time IS NULL
               AND (
                   (s.next_run_time IS NULL AND s.last_run_time IS NULL)
                   OR s.next_run_time <= :now
                   OR EXISTS (
                       SELECT 1 FROM ' . self::RUN_TABLE . ' r
                       WHERE r.schedule_code = s.code AND r.finish_time IS NULL
                         AND (r.lease_expire_time IS NULL OR r.lease_expire_time <= :run_now)
                   )
               )
               AND (s.plugin_code IS NULL OR p.state = :plugin_state)
             ORDER BY s.next_run_time, s.code
             LIMIT :limit'
        );
        $statement->bindValue(':now', $this->dialect->formatTime($now));
        $statement->bindValue(':run_now', $this->dialect->formatTime($now));
        $statement->bindValue(':plugin_state', 'installed');
        $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
        $statement->execute();
        $entries = [];
        foreach ($this->rows($statement) as $row) {
            try {
                $entries[] = $this->entry($row);
            } catch (InvalidScheduleException $exception) {
                // 单条坏配置只隔离本行：其余到期调度不能被一条坏 JSON/坏时间拖垮。
                $code = is_string($row['code'] ?? null) ? $row['code'] : '<unknown>';
                error_log('schedule 配置损坏已跳过 ' . $code . ': ' . $exception->getMessage());
            }
        }

        return $entries;
    }

    public function beginClaim(string $code, \DateTimeImmutable $now, int $leaseSeconds): ?ScheduleClaimedRun
    {
        if ($leaseSeconds < 1) {
            throw new InvalidScheduleException('调度认领租约必须是正整数秒');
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
            if (!$entry->enabled) {
                $this->pdo->rollBack();

                return null;
            }

            // 崩溃接管优先于完结判定与 next_run_time 门槛：单次任务完结标记可能
            // 已由历史实例落下，但当前实例仍未完成；先看完结标记会把这条实例永久漏掉。
            $unfinished = $this->unfinishedRun($code);
            if ($unfinished !== null) {
                return $this->reclaimUnfinished($unfinished, $entry, $now, $leaseSeconds);
            }
            $terminal = $entry->nextRunTime === null && self::timeValue($row['last_run_time'] ?? null) !== null;
            if ($terminal) {
                $this->pdo->rollBack();

                return null;
            }
            if ($entry->nextRunTime !== null && $entry->nextRunTime > $now) {
                $this->pdo->rollBack();

                return null;
            }

            $plan = SchedulePlanner::plan($entry->spec, $entry->nextRunTime, $now, 1);
            if ($plan->fireTimes === []) {
                $this->advanceWithoutRun($code, $plan->nextRunTime, $now);
                $this->pdo->commit();

                return null;
            }

            $fireTime = $plan->fireTimes[0];
            $existing = $this->runForFireTime($code, $fireTime);
            if ($existing !== null && self::timeValue($existing['finish_time'] ?? null) !== null) {
                // 实例已经完成：只把计划时间向前推进，不为同一触发点重复执行。
                $this->advanceNextRunTime($code, $plan->nextRunTime, $now);
                $this->pdo->commit();

                return null;
            }

            $token = bin2hex(random_bytes(16));
            $runId = $this->insertRun($code, $fireTime, $token, $now, $this->leaseUntil($now, $leaseSeconds));
            $this->advanceNextRunTime($code, $plan->nextRunTime, $now);
            $this->pdo->commit();

            return new ScheduleClaimedRun($entry, $token, $runId, $fireTime);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function renewClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now, int $leaseSeconds): bool
    {
        if ($leaseSeconds < 1) {
            throw new InvalidScheduleException('调度认领租约必须是正整数秒');
        }
        $this->pdo->beginTransaction();
        try {
            // MySQL 对“值未变化”的 UPDATE 返回 0；续租必须先锁行验明持有人，
            // 再写新租约，不能把 rowCount 当作所有权判断。
            $held = $this->prepare(
                'SELECT id FROM ' . self::RUN_TABLE . '
                 WHERE id = :id AND schedule_code = :schedule_code
                   AND claim_token = :claim_token AND finish_time IS NULL
                   AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now
                 FOR UPDATE'
            );
            $held->bindValue(':id', $claim->runId, PDO::PARAM_INT);
            $held->bindValue(':schedule_code', $claim->entry->code);
            $held->bindValue(':claim_token', $claim->claimToken);
            $held->bindValue(':lease_now', $this->dialect->formatTime($now));
            $held->execute();
            if (!is_array($held->fetch(PDO::FETCH_ASSOC))) {
                $this->pdo->rollBack();

                return false;
            }

            $statement = $this->prepare(
                'UPDATE ' . self::RUN_TABLE . '
                 SET lease_expire_time = :lease_expire_time
                 WHERE id = :id'
            );
            $statement->bindValue(':lease_expire_time', $this->dialect->formatTime($this->leaseUntil($now, $leaseSeconds)));
            $statement->bindValue(':id', $claim->runId, PDO::PARAM_INT);
            $statement->execute();
            $this->pdo->commit();

            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function finishRun(
        ScheduleClaimedRun $claim,
        bool $succeeded,
        \DateTimeImmutable $finishTime,
        ?string $errorCode,
        ?string $errorMessage,
    ): void {
        $this->pdo->beginTransaction();
        try {
            // 锁顺序必须与 beginClaim 一致（先 schedule 后 run）：完成与接管并发时
            // 不按同一路径排队会互相持锁等待，在双库上形成死锁。
            $lock = $this->prepare(
                'SELECT code FROM ' . self::SCHEDULE_TABLE . ' WHERE code = :code FOR UPDATE'
            );
            $lock->bindValue(':code', $claim->entry->code);
            $lock->execute();
            if (!is_array($lock->fetch(PDO::FETCH_ASSOC))) {
                throw new InvalidScheduleException('调度不存在');
            }
            $statement = $this->prepare(
                'UPDATE ' . self::RUN_TABLE . '
                 SET finish_time = :finish_time, succeeded = :succeeded,
                     error_code = :error_code, error_message = :error_message,
                     lease_expire_time = NULL
                 WHERE id = :id AND schedule_code = :schedule_code
                   AND claim_token = :claim_token AND finish_time IS NULL
                   AND lease_expire_time IS NOT NULL AND lease_expire_time > :lease_now'
            );
            $statement->bindValue(':finish_time', $this->dialect->formatTime($finishTime));
            $statement->bindValue(':succeeded', $succeeded, PDO::PARAM_BOOL);
            $statement->bindValue(':error_code', $errorCode);
            $statement->bindValue(':error_message', $errorMessage);
            $statement->bindValue(':id', $claim->runId, PDO::PARAM_INT);
            $statement->bindValue(':schedule_code', $claim->entry->code);
            $statement->bindValue(':claim_token', $claim->claimToken);
            $statement->bindValue(':lease_now', $this->dialect->formatTime($finishTime));
            $statement->execute();
            if ($statement->rowCount() !== 1) {
                throw new InvalidScheduleException('调度认领已失效，拒绝晚到回写');
            }

            // 执行记录的条件 UPDATE 已在当前事务内锁住该行；调度最近结果同生死，
            // 不留“实例已完结但终端标记缺失”的崩溃窗口。
            $schedule = $this->prepare(
                'UPDATE ' . self::SCHEDULE_TABLE . '
                 SET last_run_time = :last_run_time, last_run_succeeded = :last_succeeded,
                     update_time = :update_time
                 WHERE code = :code'
            );
            $schedule->bindValue(':last_run_time', $this->dialect->formatTime($finishTime));
            $schedule->bindValue(':last_succeeded', $succeeded, PDO::PARAM_BOOL);
            $schedule->bindValue(':update_time', $this->dialect->formatTime($finishTime));
            $schedule->bindValue(':code', $claim->entry->code);
            $schedule->execute();
            $this->pdo->commit();
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function abortClaim(ScheduleClaimedRun $claim, \DateTimeImmutable $now): void
    {
        try {
            $this->finishRun($claim, false, $now, 'interrupted', '调度执行中断');
        } catch (\Throwable) {
            // abort 是异常路径上的尽力清理，不能覆盖原始异常；已易主、
            // 租约过期或存储暂断的实例都由数据库租约兜底接管。
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function unfinishedRun(string $code): ?array
    {
        $triggerSql = $this->dialect->identifier('trigger');
        $statement = $this->prepare(
            'SELECT id, fire_time, lease_expire_time FROM ' . self::RUN_TABLE . '
             WHERE schedule_code = :schedule_code AND ' . $triggerSql . ' = :trigger
               AND finish_time IS NULL
             ORDER BY id
             LIMIT 1'
        );
        $statement->execute(['schedule_code' => $code, 'trigger' => 'schedule']);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $run
     */
    private function reclaimUnfinished(
        array $run,
        ScheduleEntry $entry,
        \DateTimeImmutable $now,
        int $leaseSeconds,
    ): ?ScheduleClaimedRun {
        $leaseExpire = self::timeValue($run['lease_expire_time'] ?? null);
        if ($leaseExpire !== null && $leaseExpire > $now) {
            $this->pdo->rollBack();

            return null;
        }
        $fireTime = self::timeValue($run['fire_time'] ?? null);
        $runId = self::intValue($run['id'] ?? null, '调度执行记录编号');
        if (!$fireTime instanceof \DateTimeImmutable) {
            // 0008 上线前留下的 unfinished 行没有实例身份，不能猜一个触发时间重放；
            // 租约过期后标记 interrupted 放行后续实例，避免升级窗口把调度永久卡死。
            $close = $this->prepare(
                'UPDATE ' . self::RUN_TABLE . '
                 SET finish_time = :finish_time, succeeded = :succeeded,
                     error_code = :error_code, error_message = :error_message,
                     lease_expire_time = NULL
                 WHERE id = :id AND finish_time IS NULL AND fire_time IS NULL
                   AND (lease_expire_time IS NULL OR lease_expire_time <= :now)'
            );
            $close->bindValue(':finish_time', $this->dialect->formatTime($now));
            $close->bindValue(':succeeded', false, PDO::PARAM_BOOL);
            $close->bindValue(':error_code', 'interrupted');
            $close->bindValue(':error_message', '调度执行中断');
            $close->bindValue(':id', $runId, PDO::PARAM_INT);
            $close->bindValue(':now', $this->dialect->formatTime($now));
            $close->execute();
            $this->pdo->commit();

            return null;
        }
        $token = bin2hex(random_bytes(16));
        $statement = $this->prepare(
            'UPDATE ' . self::RUN_TABLE . '
             SET claim_token = :claim_token, start_time = :start_time,
                 lease_expire_time = :lease_expire_time
             WHERE id = :id AND finish_time IS NULL
               AND (lease_expire_time IS NULL OR lease_expire_time <= :now)'
        );
        $statement->bindValue(':claim_token', $token);
        $statement->bindValue(':start_time', $this->dialect->formatTime($now));
        $statement->bindValue(':lease_expire_time', $this->dialect->formatTime($this->leaseUntil($now, $leaseSeconds)));
        $statement->bindValue(':id', $runId, PDO::PARAM_INT);
        $statement->bindValue(':now', $this->dialect->formatTime($now));
        $statement->execute();
        if ($statement->rowCount() !== 1) {
            $this->pdo->rollBack();

            return null;
        }
        $this->pdo->commit();

        return new ScheduleClaimedRun($entry, $token, $runId, $fireTime);
    }

    /** @return array<string, mixed>|null */
    private function runForFireTime(string $code, \DateTimeImmutable $fireTime): ?array
    {
        $triggerSql = $this->dialect->identifier('trigger');
        $statement = $this->prepare(
            'SELECT id, finish_time FROM ' . self::RUN_TABLE . '
             WHERE schedule_code = :schedule_code AND ' . $triggerSql . ' = :trigger
               AND fire_time = :fire_time
             LIMIT 1'
        );
        $statement->execute([
            'schedule_code' => $code,
            'trigger' => 'schedule',
            'fire_time' => $this->dialect->formatTime($fireTime),
        ]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function insertRun(
        string $code,
        \DateTimeImmutable $fireTime,
        string $token,
        \DateTimeImmutable $now,
        \DateTimeImmutable $leaseExpire,
    ): int {
        $triggerSql = $this->dialect->identifier('trigger');
        $sql = 'INSERT INTO ' . self::RUN_TABLE . ' (schedule_code, ' . $triggerSql . ', start_time, fire_time, claim_token, lease_expire_time)
                VALUES (:schedule_code, :trigger, :start_time, :fire_time, :claim_token, :lease_expire_time)';
        if ($this->dialect->isPostgresql()) {
            $sql .= ' RETURNING id';
        }
        $statement = $this->prepare($sql);
        $statement->bindValue(':schedule_code', $code);
        $statement->bindValue(':trigger', 'schedule');
        $statement->bindValue(':start_time', $this->dialect->formatTime($now));
        $statement->bindValue(':fire_time', $this->dialect->formatTime($fireTime));
        $statement->bindValue(':claim_token', $token);
        $statement->bindValue(':lease_expire_time', $this->dialect->formatTime($leaseExpire));
        $statement->execute();
        $id = $this->dialect->isPostgresql() ? $statement->fetchColumn() : $this->pdo->lastInsertId();
        if (!is_numeric($id) || (int) $id < 1) {
            throw new InvalidScheduleException('调度执行记录编号不正确');
        }

        return (int) $id;
    }

    private function advanceWithoutRun(string $code, ?\DateTimeImmutable $nextRunTime, \DateTimeImmutable $now): void
    {
        if ($nextRunTime === null) {
            $statement = $this->prepare(
                'UPDATE ' . self::SCHEDULE_TABLE . '
                 SET next_run_time = NULL, last_run_time = :last_run_time, update_time = :update_time
                 WHERE code = :code'
            );
            $statement->bindValue(':last_run_time', $this->dialect->formatTime($now));
        } else {
            $statement = $this->prepare(
                'UPDATE ' . self::SCHEDULE_TABLE . '
                 SET next_run_time = :next_run_time, update_time = :update_time
                 WHERE code = :code'
            );
            $statement->bindValue(':next_run_time', $this->dialect->formatTime($nextRunTime));
        }
        $statement->bindValue(':update_time', $this->dialect->formatTime($now));
        $statement->bindValue(':code', $code);
        $statement->execute();
        // 行已在 beginClaim 事务开头锁定并确认存在；MySQL 对“值未变化”的
        // UPDATE 可以返回 0，不能把它误判成推进失败（单次任务 next 本来就是 NULL）。
    }

    private function advanceNextRunTime(string $code, ?\DateTimeImmutable $nextRunTime, \DateTimeImmutable $now): void
    {
        $statement = $this->prepare(
            'UPDATE ' . self::SCHEDULE_TABLE . '
             SET next_run_time = :next_run_time, update_time = :update_time
             WHERE code = :code'
        );
        $statement->bindValue(':next_run_time', $nextRunTime === null ? null : $this->dialect->formatTime($nextRunTime));
        $statement->bindValue(':update_time', $this->dialect->formatTime($now));
        $statement->bindValue(':code', $code);
        $statement->execute();
    }

    private function leaseUntil(\DateTimeImmutable $now, int $leaseSeconds): \DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', $leaseSeconds));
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

    private static function intValue(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidScheduleException($label . '不正确');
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
