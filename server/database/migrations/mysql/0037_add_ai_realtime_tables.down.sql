-- sandadmin 1.x 宿主 · 迁移 0037 回退（MySQL 8.4+）
-- 仅用于测试库升级→回退→再升级验证与上线未写数据窗口的人工应急；生产不执行回退脚本。
-- 删除本表会丢弃 AI 供应商配置、会话与消息；若已写入数据则不可逆，靠升级前备份恢复。

DROP TABLE IF EXISTS sand_ai_message;
DROP TABLE IF EXISTS sand_ai_conversation;
DROP TABLE IF EXISTS sand_ai_provider;
