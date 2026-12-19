-- sandadmin 1.x 宿主 · 迁移 0007
-- 迁移版本（release_version）：1.1.0；兼容标记：breaking
-- 目标数据库：MySQL 8.4+；来源结构：PostgreSQL 15+ 同名迁移；由迁移执行器按账本执行一次。
-- MySQL DDL 多数隐式提交，不能依赖单事务整体回滚；失败按执行器半成品库纪律处理。
-- 语义差异：MySQL 不能在改类型时写源列换算式，过渡列只在迁移中间态存在。
-- ServerStatus 接口字段与采样表列名逐字对齐，嵌套对象按路径拍平成列名
-- （cpu.usage_percent → cpu_usage_percent）；字节列换算进 MB/GB 新列。
-- db_ok 不在接口字段里，保留：采样时数据库连通性仍要记。
-- memory 换算用 DIV 保持源库整数除法截断；disk 换算用小数除法后 ROUND 保留两位。

ALTER TABLE sand_system_metric_sample
    DROP CHECK ck_sand_system_metric_sample_cpu,
    DROP CHECK ck_sand_system_metric_sample_mem_used,
    DROP CHECK ck_sand_system_metric_sample_mem_total,
    DROP CHECK ck_sand_system_metric_sample_disk_free,
    DROP CHECK ck_sand_system_metric_sample_disk_total;

ALTER TABLE sand_system_metric_sample RENAME COLUMN sample_time TO collected_time;
ALTER TABLE sand_system_metric_sample RENAME COLUMN cpu_percent TO cpu_usage_percent;
ALTER TABLE sand_system_metric_sample RENAME COLUMN mem_used_bytes TO memory_used_mb;
ALTER TABLE sand_system_metric_sample RENAME COLUMN mem_total_bytes TO memory_total_mb;
ALTER TABLE sand_system_metric_sample RENAME COLUMN disk_free_bytes TO disk_free_gb;
ALTER TABLE sand_system_metric_sample RENAME COLUMN disk_total_bytes TO disk_total_gb;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN memory_used_transfer int NULL AFTER memory_used_mb;
UPDATE sand_system_metric_sample
    SET memory_used_transfer = memory_used_mb DIV 1048576;
ALTER TABLE sand_system_metric_sample DROP COLUMN memory_used_mb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN memory_used_transfer TO memory_used_mb;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN memory_total_transfer int NULL AFTER memory_total_mb;
UPDATE sand_system_metric_sample
    SET memory_total_transfer = memory_total_mb DIV 1048576;
ALTER TABLE sand_system_metric_sample DROP COLUMN memory_total_mb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN memory_total_transfer TO memory_total_mb;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN disk_free_transfer decimal(10,2) NULL AFTER disk_free_gb;
UPDATE sand_system_metric_sample
    SET disk_free_transfer = ROUND(disk_free_gb / 1073741824.0, 2);
ALTER TABLE sand_system_metric_sample DROP COLUMN disk_free_gb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN disk_free_transfer TO disk_free_gb;

ALTER TABLE sand_system_metric_sample
    ADD COLUMN disk_total_transfer decimal(10,2) NULL AFTER disk_total_gb;
UPDATE sand_system_metric_sample
    SET disk_total_transfer = ROUND(disk_total_gb / 1073741824.0, 2);
ALTER TABLE sand_system_metric_sample DROP COLUMN disk_total_gb;
ALTER TABLE sand_system_metric_sample
    RENAME COLUMN disk_total_transfer TO disk_total_gb;

ALTER TABLE sand_system_metric_sample ADD COLUMN cpu_cores int NULL;
ALTER TABLE sand_system_metric_sample ADD COLUMN memory_usage_percent decimal(5,2) NULL;
ALTER TABLE sand_system_metric_sample ADD COLUMN process_memory_mb int NULL;
ALTER TABLE sand_system_metric_sample ADD COLUMN process_uptime_seconds bigint NULL;

ALTER TABLE sand_system_metric_sample
    ADD CONSTRAINT ck_sand_system_metric_sample_cpu_usage
        CHECK (cpu_usage_percent IS NULL OR cpu_usage_percent >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_cpu_cores
        CHECK (cpu_cores IS NULL OR cpu_cores > 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_memory_usage
        CHECK (memory_usage_percent IS NULL OR memory_usage_percent >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_memory_used
        CHECK (memory_used_mb IS NULL OR memory_used_mb >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_memory_total
        CHECK (memory_total_mb IS NULL OR memory_total_mb >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_disk_free
        CHECK (disk_free_gb IS NULL OR disk_free_gb >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_disk_total
        CHECK (disk_total_gb IS NULL OR disk_total_gb >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_process_memory
        CHECK (process_memory_mb IS NULL OR process_memory_mb >= 0),
    ADD CONSTRAINT ck_sand_system_metric_sample_process_uptime
        CHECK (process_uptime_seconds IS NULL OR process_uptime_seconds >= 0);
