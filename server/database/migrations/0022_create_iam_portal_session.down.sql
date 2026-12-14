-- sandadmin 1.x 宿主 · 迁移 0022 回退
-- 只用于测试库验证与「刚上线未写数据」窗口的人工确认应急回退；生产不执行回退脚本。

DROP TABLE IF EXISTS iam_portal_session;
