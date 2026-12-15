-- sand-spatial floorplan · 迁移 0001
-- 迁移版本（release_version）：0.1.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；执行器单事务执行，本文件不写事务语句。

CREATE TABLE spatial_floor_plans (
    id bigint NOT NULL PRIMARY KEY,
    floor_node_id bigint NOT NULL,
    bg_file_id bigint,
    bg_image_url text,
    aspect_ratio numeric(12, 6),
    version int NOT NULL DEFAULT 1,
    layout_json jsonb NOT NULL,
    create_time timestamptz(3) NOT NULL,
    update_time timestamptz(3) NOT NULL,
    delete_time timestamptz(3),
    CONSTRAINT uk_spatial_floor_plans_floor_node_id UNIQUE (floor_node_id),
    CONSTRAINT ck_spatial_floor_plans_version CHECK (version >= 1),
    CONSTRAINT ck_spatial_floor_plans_aspect_ratio CHECK (aspect_ratio IS NULL OR aspect_ratio > 0),
    CONSTRAINT ck_spatial_floor_plans_delete_time CHECK (delete_time IS NULL)
);

COMMENT ON TABLE spatial_floor_plans IS '楼层平面图主表';
COMMENT ON COLUMN spatial_floor_plans.id IS '雪花主键，接口输出字符串';
COMMENT ON COLUMN spatial_floor_plans.floor_node_id IS '楼层空间节点编号';
COMMENT ON COLUMN spatial_floor_plans.bg_file_id IS '底图文件记录编号';
COMMENT ON COLUMN spatial_floor_plans.bg_image_url IS '底图访问地址';
COMMENT ON COLUMN spatial_floor_plans.aspect_ratio IS '画布宽高比';
COMMENT ON COLUMN spatial_floor_plans.version IS '整层统一乐观锁版本号';
COMMENT ON COLUMN spatial_floor_plans.layout_json IS '共用顶点与区域多边形布局';

CREATE TABLE spatial_floor_plan_bindings (
    id bigint NOT NULL PRIMARY KEY,
    floor_plan_id bigint NOT NULL,
    floor_node_id bigint NOT NULL,
    region_key varchar(64) NOT NULL,
    room_node_id bigint NOT NULL,
    area_ratio numeric(9, 6),
    create_time timestamptz(3) NOT NULL,
    update_time timestamptz(3) NOT NULL,
    delete_time timestamptz(3),
    CONSTRAINT fk_spatial_floor_plan_bindings_plan FOREIGN KEY (floor_plan_id) REFERENCES spatial_floor_plans (id),
    CONSTRAINT uk_spatial_floor_plan_bindings_room_node_id UNIQUE (room_node_id),
    CONSTRAINT uk_spatial_floor_plan_bindings_plan_region UNIQUE (floor_plan_id, region_key),
    CONSTRAINT ck_spatial_floor_plan_bindings_area_ratio CHECK (area_ratio IS NULL OR (area_ratio >= 0 AND area_ratio <= 1)),
    CONSTRAINT ck_spatial_floor_plan_bindings_delete_time CHECK (delete_time IS NULL)
);

CREATE INDEX ix_spatial_floor_plan_bindings_plan ON spatial_floor_plan_bindings (floor_plan_id);
CREATE INDEX ix_spatial_floor_plan_bindings_floor ON spatial_floor_plan_bindings (floor_node_id);

COMMENT ON TABLE spatial_floor_plan_bindings IS '平面图区域与房间绑定明细';
COMMENT ON COLUMN spatial_floor_plan_bindings.region_key IS '布局内区域编号';
COMMENT ON COLUMN spatial_floor_plan_bindings.room_node_id IS '房间空间节点编号';
COMMENT ON COLUMN spatial_floor_plan_bindings.area_ratio IS '区域占房间面积比例';

CREATE TABLE spatial_floor_plan_revisions (
    id bigint NOT NULL PRIMARY KEY,
    floor_plan_id bigint NOT NULL,
    version int NOT NULL,
    bg_file_id bigint,
    bg_image_url text,
    aspect_ratio numeric(12, 6),
    layout_json jsonb NOT NULL,
    bindings_json jsonb NOT NULL,
    saved_by varchar(64) NOT NULL,
    create_time timestamptz(3) NOT NULL,
    CONSTRAINT fk_spatial_floor_plan_revisions_plan FOREIGN KEY (floor_plan_id) REFERENCES spatial_floor_plans (id),
    CONSTRAINT uk_spatial_floor_plan_revisions_plan_version UNIQUE (floor_plan_id, version),
    CONSTRAINT ck_spatial_floor_plan_revisions_version CHECK (version >= 1),
    CONSTRAINT ck_spatial_floor_plan_revisions_aspect_ratio CHECK (aspect_ratio IS NULL OR aspect_ratio > 0)
);

CREATE INDEX ix_spatial_floor_plan_revisions_plan ON spatial_floor_plan_revisions (floor_plan_id, version DESC);

COMMENT ON TABLE spatial_floor_plan_revisions IS '楼层平面图最近二十版历史快照';
COMMENT ON COLUMN spatial_floor_plan_revisions.bindings_json IS '保存时的区域房间绑定快照';
COMMENT ON COLUMN spatial_floor_plan_revisions.saved_by IS '保存人编号';
