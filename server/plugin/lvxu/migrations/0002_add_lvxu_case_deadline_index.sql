-- 律序 lvxu 插件 · 迁移 0002
-- 迁移版本（release_version）：0.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；案件期限扫描索引。
CREATE INDEX ix_sand_lvxu_case_org_state_deadline ON sand_lvxu_case (org_id, state, evidence_due_date, hearing_date, appeal_due_date);
