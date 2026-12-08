-- sandadmin 1.x 宿主 · 迁移 0008
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；来源结构为 PG 同名迁移；DDL 隐式提交，失败按半成品库纪律处理。
-- 节点行永久保留；释放只清本次占用字段，并保留 reserved_until_time 防重上界，禁止物理删除后重用节点号。

CREATE TABLE sand_system_id_node (
    id int NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT '节点登记主键',
    node_id smallint NOT NULL COMMENT '编码进雪花 ID 的节点号，0–8191',
    deployment_key varchar(64) NOT NULL COMMENT '发号域内永久部署归属',
    allocation_mode varchar(8) NOT NULL COMMENT '永久分配方式，fixed 或 lease',
    owner_id varchar(32) NULL COMMENT '本次发号进程启动标识',
    lease_token varbinary(32) NULL COMMENT '本次节点占用令牌，32 字节',
    lease_expire_time datetime(3) NULL COMMENT '主库 UTC 租约排他到期时间',
    heartbeat_time datetime(3) NULL COMMENT '最近领取或续租观测时间，UTC',
    reserved_until_time datetime(3) NULL COMMENT '已提交的编码毫秒窗口排他上界，UTC',
    create_time datetime(3) NOT NULL COMMENT '登记时间，UTC',
    update_time datetime(3) NOT NULL COMMENT '最后一次登记变更时间，UTC',
    delete_time datetime(3) NULL COMMENT '软删保留位，固定为空',
    CONSTRAINT uk_sand_system_id_node_node_id UNIQUE (node_id),
    CONSTRAINT ck_sand_system_id_node_node_id CHECK (node_id BETWEEN 0 AND 8191),
    CONSTRAINT ck_sand_system_id_node_allocation_mode CHECK (allocation_mode IN ('fixed', 'lease')),
    CONSTRAINT ck_sand_system_id_node_delete_time CHECK (delete_time IS NULL),
    CONSTRAINT ck_sand_system_id_node_lease CHECK (
        (owner_id IS NULL AND lease_token IS NULL
            AND lease_expire_time IS NULL AND heartbeat_time IS NULL)
        OR
        (owner_id IS NOT NULL AND char_length(owner_id) = 32
            AND lease_token IS NOT NULL AND octet_length(lease_token) = 32
            AND lease_expire_time IS NOT NULL AND heartbeat_time IS NOT NULL
            AND heartbeat_time < lease_expire_time AND reserved_until_time IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin
  COMMENT='雪花节点永久登记、租约与编码窗口上界';
