-- sandadmin 1.x 宿主 · 迁移 0007 回退
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名回退迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：MySQL 不能在改类型时写源列换算式，过渡列只在迁移中间态存在。
-- 列名改回接口对齐前命名，MB/GB 列换回字节列，删掉新增列、还原旧 CHECK 约束。
-- 丢数据项：MB/GB 换算已截断低位、乘回字节只是近似值；4 个新增列随 DROP 删除；
-- 精度与新增列数据不可逆，数据恢复靠升级前备份。

ALTER TABLE sand_system_metric_sample
    DROP CHECK ck_sand_system_metric_sample_cpu_usage,
    DROP CHECK ck_sand_system_metric_sample_cpu_cores,
    DROP CHECK ck_sand_system_metric_sample_memory_usage,
    DROP CHECK ck_sand_system_metric_sample_memory_used,
    DROP CHECK ck_sand_system_metric_sample_memory_total,
    DROP CHECK ck_sand_system_metric_sample_disk_free,
    DROP CHECK ck_sand_system_metric_sample_disk_total,
    DROP CHECK ck_sand_system_metric_sample_process_memory,
    DROP CHECK ck_sand_system_metric_sample_process_uptime;

ALTER TABLE sand_system_metric_sample DROP COLUMN cpu_cores;
ALTER TABLE sand_system_metric_sample DROP COLUMN memory_usage_percent;
ALTER TABLE sand_system_metric_sample DROP COLUMN process_memory_mb;
ALTER TABLE sand_system_metric_sample DROP COLUMN process_uptime_seconds;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN memory_used_transfer bigint NULL AFTER memory_used_mb;
UPDATE sand_system_metric_sample
    SET memory_used_transfer = memory_used_mb * 1048576;
ALTER TABLE sand_system_metric_sample DROP COLUMN memory_used_mb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN memory_used_transfer TO mem_used_bytes;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN memory_total_transfer bigint NULL AFTER memory_total_mb;
UPDATE sand_system_metric_sample
    SET memory_total_transfer = memory_total_mb * 1048576;
ALTER TABLE sand_system_metric_sample DROP COLUMN memory_total_mb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN memory_total_transfer TO mem_total_bytes;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN disk_free_transfer bigint NULL AFTER disk_free_gb;
UPDATE sand_system_metric_sample
    SET disk_free_transfer = CAST(ROUND(disk_free_gb * 1073741824) AS SIGNED);
ALTER TABLE sand_system_metric_sample DROP COLUMN disk_free_gb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN disk_free_transfer TO disk_free_bytes;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN disk_total_transfer bigint NULL AFTER disk_total_gb;
UPDATE sand_system_metric_sample
    SET disk_total_transfer = CAST(ROUND(disk_total_gb * 1073741824) AS SIGNED);
ALTER TABLE sand_system_metric_sample DROP COLUMN disk_total_gb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN disk_total_transfer TO disk_total_bytes;

ALTER TABLE sand_system_metric_sample RENAME COLUMN cpu_usage_percent TO cpu_percent;
ALTER TABLE sand_system_metric_sample RENAME COLUMN collected_time TO sample_time;

ALTER TABLE sand_system_metric_sample
    ADD CONSTRAINT ck_sand_system_metric_sample_cpu
        CHECK (cpu_percent IS NULL OR cpu_percent >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_mem_used
        CHECK (mem_used_bytes IS NULL OR mem_used_bytes >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_mem_total
        CHECK (mem_total_bytes IS NULL OR mem_total_bytes >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_disk_free
        CHECK (disk_free_bytes IS NULL OR disk_free_bytes >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_disk_total
        CHECK (disk_total_bytes IS NULL OR disk_total_bytes >= 0);
