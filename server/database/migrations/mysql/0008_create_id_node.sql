-- sandadmin 1.x 宿主 · 迁移 0008
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构为 PG 同名迁移；DDL 隐式提交，失败按半成品库纪律处理。
-- 节点行永久保留；释放只清本次占用字段，并保留 reserved_until_time 防重上界，禁止物理删除后重用节点号。
-- node_id 在发号域唯一；fixed 与 lease 通过 allocation_mode 登记互斥号段。
-- 占用四元组必须整体存在或整体为空。

CREATE TABLE IF NOT EXISTS sand_system_id_node (
    id                  int unsigned  NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT '自增主键',
    node_id             smallint unsigned NOT NULL COMMENT '编码进雪花 ID 的节点号，0-8191；在发号域唯一',
    deployment_key      varchar(64)   NOT NULL COMMENT '节点号段归属的部署登记键',
    allocation_mode     varchar(8)    NOT NULL COMMENT '分配方式：fixed 固定配置 / lease 动态租用；同一 node_id 只能有一种方式',
    owner_id            varchar(64)   NULL COMMENT '本次进程启动的占用者标识；空闲时为空',
    lease_token         varbinary(32) NULL COMMENT '本次占用的 32 字节随机令牌；空闲时为空',
    lease_expire_time   datetime(3)   NULL COMMENT '本次占用到期的 UTC 时间；空闲时为空',
    heartbeat_time      datetime(3)   NULL COMMENT '本次占用最近心跳的 UTC 时间；空闲时为空',
    reserved_until_time datetime(3)   NULL COMMENT '历次已提交预留雪花时间窗口的排他上界；节点释放后也保留',
    create_time         datetime(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    update_time         datetime(3)   NOT NULL COMMENT '更新时间',
    delete_time         datetime(3)   NULL COMMENT '软删除时间；占用期间必须为空，节点号不因删除标记而重用',
    CONSTRAINT uk_sand_system_id_node_node_id UNIQUE (node_id),
    CONSTRAINT ck_sand_system_id_node_node_id CHECK (node_id BETWEEN 0 AND 8191),
    CONSTRAINT ck_sand_system_id_node_allocation_mode
        CHECK (allocation_mode IN ('fixed', 'lease')),
    CONSTRAINT ck_sand_system_id_node_lease CHECK (
        (owner_id IS NULL AND lease_token IS NULL
            AND lease_expire_time IS NULL AND heartbeat_time IS NULL)
        OR
        (owner_id IS NOT NULL AND lease_token IS NOT NULL
            AND octet_length(lease_token) = 32
            AND lease_expire_time IS NOT NULL AND heartbeat_time IS NOT NULL
            AND heartbeat_time < lease_expire_time
            AND reserved_until_time IS NOT NULL AND delete_time IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
    COMMENT='雪花节点登记。节点行永久保留，释放不重用，reserved_until_time 是已提交时间窗口排他上界';
