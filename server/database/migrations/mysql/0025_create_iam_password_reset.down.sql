-- sandadmin 1.x 宿主 · 迁移 0025 回退
-- 迁移版本（release_version）：1.3.0；兼容标记：compatible
-- 只用于测试库验证与「刚上线未写数据」窗口的人工确认应急回退；生产不执行回退脚本。

DROP TABLE iam_password_reset;
