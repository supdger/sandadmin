-- 律序 lvxu 插件 · 迁移 0002 回退
-- 迁移版本（release_version）：0.2.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0002_add_lvxu_case_deadline_index。
DROP INDEX ix_sand_lvxu_case_org_state_deadline ON sand_lvxu_case;
