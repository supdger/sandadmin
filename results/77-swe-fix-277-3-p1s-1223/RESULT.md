# PR #277 最后 3 处 P1 修复结果

- 仓库：`supdger/sandadmin`
- 分支：`docs/1x-oss-release-and-prod-baseline-1222`
- PR：<https://github.com/supdger/sandadmin/pull/277>
- 提交 SHA：`d0a228a15c76a55bc279536e2cb5fcf3460ce61c`
- 提交标题：`fix: close remaining production baseline gaps`
- 推送结果：已推送到 `origin/docs/1x-oss-release-and-prod-baseline-1222`；`git ls-remote` 核对远端 SHA 为 `d0a228a15c76a55bc279536e2cb5fcf3460ce61c`
- DCO：提交含 `Signed-off-by: supdger <supdger@163.com>`

## 已修复

1. `SECURITY.md`：删除“如启用静态直出/只读 alias”的残余口径，明确私有附件只能经带鉴权的 `/api/admin/v1/files/{file_id}/download` 后端下载接口访问，禁止通过 `/uploads/` 或任何指向 `server/runtime/files` 的公开静态 alias 直出。
2. `server/plugin/sandadmin/src/Infra/Log/SizeRotatingFileHandler.php`：`closeStaleStream()` 在 `stat()` 前调用 `clearstatcache(true, $this->url)`，避免 PHP stat 缓存让进程把已轮转旧 inode 误判为当前文件。
3. `docker-compose.prod.yml`：MySQL 健康检查改为 `MYSQL_PWD="$${MYSQL_PASSWORD}"`，口令值始终作为同一个 shell 赋值词传入。

## 回归补充

- `SizeRotatingFileHandlerTest::testWriterReopensRecreatedFileAfterExternalRotation`：用独立 PHP 进程模拟另一 worker 将当前日志改名并重建同名文件；在实现修复前实测失败，`second-worker-line` 被写入归档文件；修复后通过。
- `ProductionDeploymentBaselineTest::testSecurityPolicyRequiresAuthenticatedPrivateFileDownload`：锁定 `SECURITY.md` 的鉴权下载口径并防止静态直出指引回潮。
- `tests/prod-compose-template-test.sh`：模板测试口令改为包含空格，并精确断言渲染结果包含 `MYSQL_PWD="$${MYSQL_PASSWORD}"`。

## 实测验证

- 新增日志回归修复前：失败，证据为归档文件错误包含 `second-worker-line`。
- 相关 PHPUnit：`vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite unit --filter 'SizeRotatingFileHandlerTest|ProductionDeploymentBaselineTest'`：10 tests / 79 assertions，通过，退出码 0。
- 全量 PHPUnit unit+contract：`vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite unit,contract`：2286 tests / 12238 assertions，通过，退出码 0；套件自身报告 129 个 incomplete，另有仓库既有 5 条 PHPUnit 12 doc-comment 元数据弃用提示，均非失败。
- Compose 模板：`bash tests/prod-compose-template-test.sh`：PASS。
- PHPStan：`vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --no-progress --memory-limit=512M`：No errors。
- deptrac：`vendor/bin/deptrac analyse --config-file=plugin/sandadmin/deptrac.yaml`：0 violations / 0 warnings / 0 errors。
- TypePHP diff 检查：`php tools/typephp_check.php`：FAIL=0，WARN=0。
- 命名自查：`naming_check.py code --diff`、`notes --diff`、`terms --diff` 均无 FAIL。
- 格式检查：`git diff --check` 通过；提交后 `git diff HEAD^ HEAD --check` 通过。
- 暂存内容审查：`scan_change_quality.py --repository-review prepare/record/check` 已记录并匹配实际暂存树；临时克隆内 pre-commit hook 实测通过。
- 未执行：生产部署、全站人工验收（本任务范围仅为 PR 分支修复、测试、提交与推送）。

## 清理

临时克隆目录 `/Users/supdger/agent-work/assistant/77-swe-fix-277-3-p1s-1223/sandadmin-pr277` 已删除；其中的 `server/vendor`、PHPUnit cache 与测试临时文件随克隆一并清理。未触碰 `/Users/code`。
