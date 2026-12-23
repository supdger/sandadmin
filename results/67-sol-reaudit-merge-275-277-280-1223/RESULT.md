# PR #275/#277/#280 Sol 终审与合入主干结果（含 #273 兜底合入）

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: 275
- 实际合入主干：#275
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: 275

## PR #275 · 通过合入

- `server/plugin/sandadmin/src/Module/Auth/AdminInitializer.php:374–405` 只向稳定 `code` 匹配、`is_system` 为真且 `extension_key` 为空的字典组补种。同名或同码已被自建组或插件组占用时，整组跳过。
- 同文件 `:410–441` 保留已有字典项。组内已有默认项时，新增种子以非默认项写入。PostgreSQL 和 MySQL 基线迁移也分别约束每组最多一个默认项。`InitialAdminIntegrationTest.php:55–102` 覆盖首装和重复初始化，`:102–199` 覆盖保留自建组、原有授权和默认项。

## PR #277 · 退回返修

默认 Nginx 和宝塔模板已移除 `/uploads/` 静态直出。MySQL 首装的管理员连接已通过 `server/plugin/sandadmin/src/Module/Setup/SetupEnvironment.php:677–684` 获得证书校验选项。剩余三个阻断项：

1. **部署文档仍引导恢复私有附件直出。** `DEPLOYMENT.md:24` 仍推荐 `/uploads/` alias，`docs/deploy/baota-sandadmin.conf:3` 仍提示修改该别名。删除旧指引，明确升级时移除旧 `location`。验收旧 URL 取不到私有文件，下载 API 对匿名和无权账号分别返回 401、403，有权账号可以下载。
2. **Compose 首装的凭据与数据库就绪未闭环。** `docker/prod/setup-install.sh:7–20` 的空值检查会放行纯空白口令。`server/plugin/sandadmin/app/command/SandInstallCommand.php:181–183,294–306,329–331` 会裁剪口令，可能导致随机管理员密码被回显，或数据库口令与数据库容器收到的值不一致。`docker-compose.prod.yml:165–189` 和 `docs/deploy-production.md:363–375` 也缺少首装前的 MySQL 就绪等待。统一凭据校验和传递规则，限制 `.env.compose` 权限并处理首装后无需保留的凭据。验收从空卷使用业务账号经 `verify-full` 完成迁移和登录，错误 CA、错误主机名及纯空白口令均安全失败，日志无口令。[Docker Compose 启动顺序](https://docs.docker.com/compose/how-tos/startup-order)
3. **持久日志上限在多进程下失效。** `server/plugin/sandadmin/src/Infra/Log/SizeRotatingFileHandler.php:61–62,73–108` 在实际写入前释放轮转锁，其他 worker 可继续写已归档的旧文件句柄。将句柄复核、轮转与写入放入同一跨进程锁，验证多 worker 下活动文件、归档份数和实际磁盘占用均受限。同目录 `StdoutLogCap.php:50–60` 还需限制单次读取量，并落实可验证的容量保护。每秒巡检只能作为软阈值。[锁定版本的 Monolog 流处理器](https://github.com/Seldaek/monolog/blob/bf2403f591c5a431b6e0e1170cbadd3d64499564/src/Monolog/Handler/StreamHandler.php#L124-L177)

## PR #280 · 退回返修

`server/app/Mcp/Dev/ToolRegistry.php:20–63` 只暴露三个无参数只读探针。`SchemaInspector.php:17–58` 只解析迁移文本，没有数据库连接或任意 SQL 执行入口。`McpDispatcher.php:98–111` 没有 AI 自批或落盘方法。`DevWriteGuard.php:73–89` 已在首次目标写入前保存执行登记。剩余四个阻断项：

1. **生产拒启漏掉官方配置格式。** `server/app/Mcp/Dev/EnvironmentGuard.php:60–88` 的手写解析对 `server/.env.example:5` 中合法的 `APP_ENV = production` 实测返回空值。按宿主 `server/support/bootstrap.php:45–49` 的 Dotenv 语义读取配置，并保留进程环境的生产否决。验收进程环境为生产、`.env` 为生产、存在发行标记三种情况均从 CLI 退出 69，stdout 为空。
2. **防覆盖账本会丢记录。** `server/app/Mcp/Dev/DevWriteGuard.php:127–143,153–158,183–233` 使用不同目标锁读改写同一账本，不同目标并发时可丢失记录。已有文件缺少可信账本时，又可以凭重新登记的当前哈希被覆盖。统一目标复核、写入和账本更新的跨进程锁边界，已有文件缺少可信记录时拒写。验收同目标争用安全退避、不同目标并发后两条记录均保留，人工修改和账本缺失均保留原文件。
3. **MySQL 结构探针返回错误。** `server/app/Mcp/Dev/SchemaInspector.php:94–115` 未正确处理带 `ENGINE`、`COMMENT` 的 MySQL 建表语句。只读检查确认漏报 `sand_system_role` 等表，并把 `CREATE`、`ON` 误报为列名。用仓内双库迁移验证表和列摘要准确，探针仍只读取文本。
4. **新增测试未进入 CI。** `server/plugin/sandadmin/phpunit.xml.dist:9–18` 未纳入 `server/tests/Unit/Mcp/Dev`，`.github/workflows/merge-gates.yml:130` 仍使用该套件。将五个新增测试类接入现有门禁，并验证 CI 实际发现和执行。

审查基线为 `340520da8d24`，三个候选依次为 `6edc53e7463e`、`49e0553943de`、`345ccddd6b52`。候选之间及与主干新增改动均无路径交集。差异格式、变更 PHP 语法、两份 Shell 脚本语法和四个 Compose profile 的配置渲染均通过。本地未运行 PHPUnit、容器首装或部署。GitHub CLI 未能联网，CI 状态由合入脚本检查。`./repo` 保持干净。

模型记录：主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `audit_275`、`audit_277`、`audit_280` 均请求继承父配置，实际记录均为 `gpt-6.2-sol / high / openai`。
## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/275	No findings left on this commit
dependency-audit	pass	1m7s	https://github.com/supdger/sandadmin/actions/runs/51284518644/job/158420048490	
dependency-audit	pass	1m0s	https://github.com/supdger/sandadmin/actions/runs/51284526402/job/158420069948	
mysql-integration-mysql8.4	pass	3m37s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046372	
mysql-integration-mysql8.4	pass	5m47s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070435	
phpstan	pass	30s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046309	
phpstan	pass	25s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070477	
phpunit	pass	23s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046351	
phpunit	pass	25s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070499	
postgres-integration-pg15	pass	2m36s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046341	
postgres-integration-pg15	pass	2m36s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070271	
postgres-integration-pg17	pass	2m46s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046420	
postgres-integration-pg17	pass	2m40s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070442	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046278	
security-regression	pass	16s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420069890	
test-integrity	pass	9s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420046516	
test-integrity	pass	12s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070129	
快档：pre-merge --fast（本地同一套门禁）	pass	3m4s	https://github.com/supdger/sandadmin/actions/runs/51284518581/job/158420045897	
快档：pre-merge --fast（本地同一套门禁）	pass	4m28s	https://github.com/supdger/sandadmin/actions/runs/51284526556/job/158420070365	
```

=== RUN COMPLETE ===
