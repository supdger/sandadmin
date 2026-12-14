# 异步任务与定时调度候选结构契约

本文记录现行运行契约与仍未落地的候选结构。`0031_add_task_schedule_execution_lease` 已是可执行迁移，为任务与调度补租约/实例身份列；`0032_seed_host_schedules` 登记宿主调度行。任务级 `available_time`、`dead_letter_time` 仍暂存在 `payload.__queue` 保留键内，读写时对业务载荷剥离该键；封存的 0001–0007 不改。

## 现行存储契约

### `sand_system_task_run`

- 幂等：`(type, idempotency_key)` 唯一；重复投递返回首次任务。
- 租约：每次认领生成随机 `lease_token`，与 `locked_by + lease_expire_time` 一起写入；续租、终结与主动归还都必须在数据库 `WHERE` 中同时匹配 token、running 状态与未过期租约，旧持有人晚到回写被拒绝。租约过期后可被其他 worker 用 `SELECT ... FOR UPDATE SKIP LOCKED` 回收，回收必定换发新 token；0017 前留下的无租约 running 行按崩溃残留回收，不永久占用类型并发名额。
- 退避：失败后回到 `queued`，`payload.__queue.available_time` 是 UTC RFC3339 秒级时间；未到点不可认领。
- 死信：达到 `max_attempts` 后进入 `failed`，`payload.__queue.dead_letter_time` 标记进入死信时间；重放时重置 `attempt`、错误、租约、起止时间与队列元数据。
- 单次延时任务：复用同一队列，投递时写 `available_time`，到点前不占用 worker。

### `sand_system_schedule`

- `schedule` JSON 兼容既有 `{freq, interval?, time?, weekday?, monthday?}`。
- 新增标准 cron 形状：`{"freq":"cron","cron":"分 时 日 月 周","misfire":"skip|fire_once|run_all"}`。
- 新增单次形状：`{"freq":"once","once_at":"RFC3339 时间","misfire":"skip|fire_once|run_all"}`。
- `next_run_time` 为 NULL 表示尚未初始化；调度器首轮只计算下次时间，不把初始化本身当漏触发。
- 执行防重入：Redis `SET NX PX` 是第一道锁；数据库最终兜底改成短事务认领加条件完成。认领事务只锁定调度行、写入/接管执行实例并推进 `next_run_time`，提交后才在事务外执行 handler。
- 计划触发实例：`sand_system_schedule_run.fire_time` 记录本次计划触发时间，`(schedule_code, trigger, fire_time)` 唯一；崩溃接管复用同一 run 与 fire_time，处理器的副作用必须按该实例身份幂等。
- 调度租约：`claim_token + lease_expire_time` 是结果回写门票；`finishRun` 在同一个条件完成事务内回写执行记录与调度最近结果，只在 token 匹配、记录未完结且租约未过期时生效。过期实例可由其他 worker 接管，旧持有人晚到写不进门。
- 崩溃恢复扫描不得只依赖新的 `next_run_time`：过期未完成实例即使已经把下一次时间推到明天/下周，也必须独立进入限批扫描；行锁认领先查可恢复实例，再判断是否能认领新触发点。管理员改时间定义时，`schedule` 与按新定义重算的 `next_run_time` 在同一条 UPDATE 中落地，旧定义算出的未来触发点立即作废，已在执行的实例保留到安全终点；规范化后的触发时间定义未变化时不得重算，否则 interval 会把 pending occurrence 顺延一个周期；当前行读取、定义比较和写回必须处于同一条 `SELECT ... FOR UPDATE` 事务，避免并发保存把定义与触发点拼错。
- 宿主内置调度：`host.log-cleanup` 与 `host.message-cleanup` 在代码清单中成对登记默认时间与处理实例，0018 只登记数据库行，管理员覆盖仍写 `schedule` JSON。插件 cron 的处理实例不按清单类名字符串动态实例化，待统一插件扩展位注册机制合并。

## 候选正式迁移（尚未执行的部分）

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
