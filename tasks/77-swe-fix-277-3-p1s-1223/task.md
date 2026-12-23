# 本地免费 SWE 任务：修完 PR #277 最后 3 处小 P1

- 仓库：`supdger/sandadmin`（在临时目录克隆，切到分支 `docs/1x-oss-release-and-prod-baseline-1222`，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 关联 PR：https://github.com/supdger/sandadmin/pull/277
- 规则：在原分支追加 `git commit -s` DCO 提交并推送，禁止新建 PR，禁止 force-push，禁止改动无关文件。

## 必须修复的 3 处精准 P1

1. **`SECURITY.md:75-76`**：彻底删除残余的私有附件静态直出指引（`/uploads/` 或 `runtime/files` 静态直出），明确私有附件只能走带鉴权的后端下载接口。
2. **`SizeRotatingFileHandler.php:152-166`**：在 `closeStaleStream()` 调用 `stat()` 之前补齐 `clearstatcache(true, $this->url)`，防止 PHP stat 缓存导致多进程继续写入已轮转的旧 inode；补充对应单测回归。
3. **`docker-compose.prod.yml:191`**：给 `MYSQL_PWD` 加上双引号（避免含空格的口令在 shell 中被拆词）；补充或复核对应测试。

## 验收与交付

1. 运行相关单元测试和 `git diff --check`，确保零语法/格式/静态分析报错。
2. 使用 `git commit -s` 追加提交并 `git push origin docs/1x-oss-release-and-prod-baseline-1222`。
3. 清理临时目录，在 `RESULT.md` 中汇报提交 SHA 与实测结果。
