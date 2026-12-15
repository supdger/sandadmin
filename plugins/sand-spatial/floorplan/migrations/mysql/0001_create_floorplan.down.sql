-- sand-spatial floorplan · 迁移 0001 回退
-- 本回退会删除三张空表；若已有数据则属于不可逆丢数据场景，靠升级前备份恢复。

DROP TABLE IF EXISTS spatial_floor_plan_revisions;
DROP TABLE IF EXISTS spatial_floor_plan_bindings;
DROP TABLE IF EXISTS spatial_floor_plans;
