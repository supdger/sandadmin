# 异步任务与定时调度候选结构契约

本文只是候选草案和运行契约，不是可执行迁移；当前版本不改 `server/database/migrations/` 底座文件，也不在生产执行 DDL。现行实现为了兼容既有基线，把任务级 `available_time`、`dead_letter_time` 暂存在 `payload.__queue` 保留键内；读写时会对业务载荷剥离该键。

## 现行存储契约

### `sand_system_task_run`

- 幂等：`(type, idempotency_key)` 唯一；重复投递返回首次任务。
- 租约：`running + locked_by + lease_expire_time`；租约过期后可被其他 worker 用 `SELECT ... FOR UPDATE SKIP LOCKED` 回收。
- 退避：失败后回到 `queued`，`payload.__queue.available_time` 是 UTC RFC3339 秒级时间；未到点不可认领。
- 死信：达到 `max_attempts` 后进入 `failed`，`payload.__queue.dead_letter_time` 标记进入死信时间；重放时重置 `attempt`、错误、租约、起止时间与队列元数据。
- 单次延时任务：复用同一队列，投递时写 `available_time`，到点前不占用 worker。

### `sand_system_schedule`

- `schedule` JSON 兼容既有 `{freq, interval?, time?, weekday?, monthday?}`。
- 新增标准 cron 形状：`{"freq":"cron","cron":"分 时 日 月 周","misfire":"skip|fire_once|run_all"}`。
- 新增单次形状：`{"freq":"once","once_at":"RFC3339 时间","misfire":"skip|fire_once|run_all"}`。
- `next_run_time` 为 NULL 表示尚未初始化；调度器首轮只计算下次时间，不把初始化本身当漏触发。
- 执行防重入：Redis `SET NX PX` 是第一道锁，`sand_system_schedule` 行锁事务是最终兜底；事务回滚时执行记录与 `next_run_time` 一起回滚，不丢触发。

## 候选正式迁移（暂不执行）

目标：把队列可见时间、死信时间提升为一等列，避免 claimant 扫描载荷 JSON；调度表补充显式时区与漏触发策略列。PostgreSQL 15+ 草案：

```sql
ALTER TABLE sand_system_task_run
    ADD COLUMN available_time timestamptz(0) NULL,
    ADD COLUMN dead_letter_time timestamptz(0) NULL;

CREATE INDEX ix_sand_system_task_run_available
    ON sand_system_task_run (available_time)
    WHERE state = 'queued';

CREATE INDEX ix_sand_system_task_run_dead_letter
    ON sand_system_task_run (dead_letter_time)
    WHERE state = 'failed';

ALTER TABLE sand_system_schedule
    ADD COLUMN timezone varchar(64) NOT NULL DEFAULT 'UTC',
    ADD COLUMN misfire varchar(16) NOT NULL DEFAULT 'fire_once',
    ADD CONSTRAINT ck_sand_system_schedule_misfire
        CHECK (misfire IN ('skip', 'fire_once', 'run_all')),
    ADD CONSTRAINT ck_sand_system_schedule_timezone
        CHECK (timezone ~ '^[A-Za-z0-9_+\-/]{1,64}$');

CREATE INDEX ix_sand_system_schedule_next_run_time
    ON sand_system_schedule (next_run_time)
    WHERE enabled = TRUE;
```

MySQL 8.4 LTS+ 草案：

```sql
ALTER TABLE sand_system_task_run
    ADD COLUMN available_time datetime NULL,
    ADD COLUMN dead_letter_time datetime NULL;

CREATE INDEX ix_sand_system_task_run_available
    ON sand_system_task_run (available_time);
CREATE INDEX ix_sand_system_task_run_dead_letter
    ON sand_system_task_run (dead_letter_time);

ALTER TABLE sand_system_schedule
    ADD COLUMN timezone varchar(64) NOT NULL DEFAULT 'UTC',
    ADD COLUMN misfire varchar(16) NOT NULL DEFAULT 'fire_once',
    ADD CONSTRAINT ck_sand_system_schedule_misfire
        CHECK (misfire IN ('skip', 'fire_once', 'run_all')),
    ADD CONSTRAINT ck_sand_system_schedule_timezone
        CHECK (REGEXP_LIKE(timezone, '^[A-Za-z0-9_+/-]{1,64}$'));

CREATE INDEX ix_sand_system_schedule_next_run_time
    ON sand_system_schedule (next_run_time);
```

## 迁移前后兼容要求

1. 候选迁移执行前，应用必须先能同时读写 `payload.__queue` 与正式列；当前版本已满足载荷口径。
2. 候选迁移执行时，一次性回填正式列并清空 `payload.__queue`；回填脚本必须按主键分批，不能锁全表。
3. 全部节点升级到只读正式列后，才允许删除兼容读；`payload.__queue` 保留键永远不能暴露给业务处理器。
4. 回滚按仓库规矩只提供 `.down.sql` 候选，不在生产自动执行 down。
