-- sand-spatial floorplan · 迁移 0001
-- 迁移版本（release_version）：0.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；DDL 隐式提交，失败按半成品库纪律处理。

CREATE TABLE spatial_floor_plans (
    id bigint NOT NULL PRIMARY KEY COMMENT '雪花主键，接口输出字符串',
    floor_node_id bigint NOT NULL COMMENT '楼层空间节点编号',
    bg_file_id bigint NULL COMMENT '底图文件记录编号',
    bg_image_url text NULL COMMENT '底图访问地址',
    aspect_ratio decimal(12, 6) NULL COMMENT '画布宽高比',
    version int NOT NULL DEFAULT 1 COMMENT '整层统一乐观锁版本号',
    layout_json json NOT NULL COMMENT '共用顶点与区域多边形布局',
    create_time datetime(3) NOT NULL COMMENT '创建时间，UTC',
    update_time datetime(3) NOT NULL COMMENT '更新时间，UTC',
    delete_time datetime(3) NULL COMMENT '软删保留位，固定为空',
    CONSTRAINT uk_spatial_floor_plans_floor_node_id UNIQUE (floor_node_id),
    CONSTRAINT ck_spatial_floor_plans_version CHECK (version >= 1),
    CONSTRAINT ck_spatial_floor_plans_aspect_ratio CHECK (aspect_ratio IS NULL OR aspect_ratio > 0),
    CONSTRAINT ck_spatial_floor_plans_delete_time CHECK (delete_time IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='楼层平面图主表';

CREATE TABLE spatial_floor_plan_bindings (
    id bigint NOT NULL PRIMARY KEY COMMENT '雪花主键，接口输出字符串',
    floor_plan_id bigint NOT NULL COMMENT '楼层平面图编号',
    floor_node_id bigint NOT NULL COMMENT '楼层空间节点编号',
    region_key varchar(64) NOT NULL COMMENT '布局内区域编号',
    room_node_id bigint NOT NULL COMMENT '房间空间节点编号',
    area_ratio decimal(9, 6) NULL COMMENT '区域占房间面积比例',
    create_time datetime(3) NOT NULL COMMENT '创建时间，UTC',
    update_time datetime(3) NOT NULL COMMENT '更新时间，UTC',
    delete_time datetime(3) NULL COMMENT '软删保留位，固定为空',
    CONSTRAINT fk_spatial_floor_plan_bindings_plan FOREIGN KEY (floor_plan_id) REFERENCES spatial_floor_plans (id),
    CONSTRAINT uk_spatial_floor_plan_bindings_room_node_id UNIQUE (room_node_id),
    CONSTRAINT uk_spatial_floor_plan_bindings_plan_region UNIQUE (floor_plan_id, region_key),
    CONSTRAINT ck_spatial_floor_plan_bindings_area_ratio CHECK (area_ratio IS NULL OR (area_ratio >= 0 AND area_ratio <= 1)),
    CONSTRAINT ck_spatial_floor_plan_bindings_delete_time CHECK (delete_time IS NULL),
    KEY ix_spatial_floor_plan_bindings_plan (floor_plan_id),
    KEY ix_spatial_floor_plan_bindings_floor (floor_node_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='平面图区域与房间绑定明细';

CREATE TABLE spatial_floor_plan_revisions (
    id bigint NOT NULL PRIMARY KEY COMMENT '雪花主键，接口输出字符串',
    floor_plan_id bigint NOT NULL COMMENT '楼层平面图编号',
    version int NOT NULL COMMENT '保存时版本号',
    bg_file_id bigint NULL COMMENT '保存时底图文件记录编号',
    bg_image_url text NULL COMMENT '保存时底图地址',
    aspect_ratio decimal(12, 6) NULL COMMENT '保存时画布宽高比',
    layout_json json NOT NULL COMMENT '保存时布局快照',
    bindings_json json NOT NULL COMMENT '保存时绑定快照',
    saved_by varchar(64) NOT NULL COMMENT '保存人编号',
    create_time datetime(3) NOT NULL COMMENT '保存时间，UTC',
    CONSTRAINT fk_spatial_floor_plan_revisions_plan FOREIGN KEY (floor_plan_id) REFERENCES spatial_floor_plans (id),
    CONSTRAINT uk_spatial_floor_plan_revisions_plan_version UNIQUE (floor_plan_id, version),
    CONSTRAINT ck_spatial_floor_plan_revisions_version CHECK (version >= 1),
    CONSTRAINT ck_spatial_floor_plan_revisions_aspect_ratio CHECK (aspect_ratio IS NULL OR aspect_ratio > 0),
    KEY ix_spatial_floor_plan_revisions_plan (floor_plan_id, version DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_bin COMMENT='楼层平面图最近二十版历史快照';
