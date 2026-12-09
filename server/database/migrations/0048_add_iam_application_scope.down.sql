-- sandadmin 1.x 宿主 · 迁移 0048 回退
-- 只用于测试库验证与「刚上线未写数据」窗口的人工确认应急回退；生产不执行回退脚本。

ALTER TABLE iam_application DROP CONSTRAINT IF EXISTS ck_iam_application_allowed_scopes;
ALTER TABLE iam_application DROP COLUMN IF EXISTS allowed_scopes;
