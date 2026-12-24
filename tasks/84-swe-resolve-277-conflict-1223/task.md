# 本地免费 SWE 任务：解决 PR #277 与最新 main 的合并冲突

- 仓库：`supdger/sandadmin`（在临时目录克隆，切到分支 `docs/1x-oss-release-and-prod-baseline-1222`，绝不碰 `/Users/code`；完结后清理临时克隆目录）
- 关联 PR：https://github.com/supdger/sandadmin/pull/277
- 规则：合入 `origin/main` 解冲突并用 `git commit -s` 追加提交推送到原分支，禁止新建 PR，禁止 force-push。

## 要求
1. `git fetch origin main` 并 `git merge origin/main` 解决全部冲突。
2. 严禁丢失 `origin/main`（尤其是 `#272`、`#263` 已合入的安全加固：PG 非超管账号、默认回环绑定、生产制品等）或 `#277` 已修完的 3 处 P1（删除 `SECURITY.md` 残余 `/uploads/` 直出指引、`SizeRotatingFileHandler::closeStaleStream()` 的 `clearstatcache(true, $this->url)`、`docker-compose.prod.yml` 中 `MYSQL_PWD="$${MYSQL_PASSWORD}"`）。
3. 跑通 `php tools/check-production-baseline.php`、`bash tools/pre-merge.sh --fast` 与 `git diff --check`。
4. 推送后清理临时目录，在 `RESULT.md` 中汇报最新提交 SHA 与实测结果。
