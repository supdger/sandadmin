-- 律序 lvxu 插件 · 迁移 0001 回退
-- 迁移版本（release_version）：0.2.0；兼容标记：compatible
-- 目标数据库：PostgreSQL 15+；精确撤销 0001_create_lvxu_case。
DROP TABLE sand_lvxu_case;
