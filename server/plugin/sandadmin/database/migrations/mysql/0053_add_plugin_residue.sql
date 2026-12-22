-- sandadmin 1.x 宿主 · 迁移 0053
-- 迁移版本（release_version）：1.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；sand_system_plugin 新增 residue 列。

ALTER TABLE sand_system_plugin
    ADD COLUMN residue json NULL COMMENT '卸载后保留数据与迁移快照摘要';
