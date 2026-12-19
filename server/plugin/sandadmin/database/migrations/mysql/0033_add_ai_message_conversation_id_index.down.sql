-- sandadmin 1.x 宿主 · 迁移 0033 回退
-- 迁移版本（release_version）：1.1.0；兼容标记：compatible
-- 目标数据库：MySQL 8.4+；精确撤销 0033_add_ai_message_conversation_id_index。
DROP INDEX ix_sand_ai_message_conversation_id ON sand_ai_message;
