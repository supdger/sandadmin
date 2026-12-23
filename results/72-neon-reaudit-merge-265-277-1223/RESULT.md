# PR #265/#277 Gemini 4 Neon 终审与合入主干结果

- 实际合入主干：#265
- 退回返修：#277(rc:0)
- 合入失败：无
- 跳过项：无

---

## PR #265

VERDICT: APPROVE

审查结论（PR #265 `feat/1x-s15-plugin-catalog-and-release-metadata-1221`）：

1. **兼容范围与宿主 `PluginPackageManifest` 对齐（已闭环）**
   - `docs/contracts/catalog.schema.json` 与 `tests/catalog/lib/CatalogValidator.php` 强制 `kernel_api.min` / `kernel_api.max` 必填、`min <= max` 且同主版本，非 `retired` 条目闭区间须覆盖目录对齐的内核 API 版本；`requires` 强制采用 `min,max` 同主版本闭区间。
   - 新增 `server/plugin/sandadmin/tests/Unit/Module/Package/CatalogManifestParityTest.php`，对同主版本闭区间、缺上限、区间颠倒、跨主版本及比较器写法等用例与宿主 `PluginPackageManifest::parse()` 进行同口径对照断言并随 `phpunit` 通过。

2. **双库与未退役无环依赖求解（已闭环）**
   - `CatalogValidator::validateDependencyResolutions()` 针对所有非 `retired` 插件版本，按其声明支持的每个数据库驱动（`pgsql` / `mysql`）分别执行回溯搜索与三色 DFS 环检测，过滤 `retired` 与不支持对应驱动的候选版本，准确拦截单库缺支持、仅剩退役依赖及多插件依赖环，并由对应非法夹具覆盖验证。

3. **三类工件防路径点段穿越与独立内核信任根公钥校验（已闭环）**
   - `catalog.schema.json` 与 `CatalogValidator::validateTrustedReleaseUrl()` / `releasePathNormalizationError()` 对 zip、分离签名（`.sig`/`.asc`）和外部 SBOM 三类工件统一执行双层校验：硬编码锁定 `https://github.com`（禁显式端口、凭据、查询串与片段），拦截 `%` 编码穿越、反斜杠、空路径段和 `.`/`..` 点段，并在 `tests/catalog/run.php` 中对三类工件全部完成 9 组变异测试。
   - 公钥校验完全以构造器注入的内核信任根（`package-trust-root.json`，自动剔除 `revoked_kids`）为准，禁止目录自报公钥或开发测试钥冒充正式目录信任根。

4. **安全性与门禁检查**
   - 未发现新引入的 P0/P1 安全、权限或破坏性缺陷；正式 `catalog.json` 已切换为合规空目录 `plugins: []`，无占位符或假摘要。
   - `phpstan`、`phpunit`、`security-regression`、`test-integrity`、`dependency-audit`、`pre-merge --fast`、PostgreSQL 15/17 与 MySQL 8.4 集成测试及 Devin Review 全部通过，满足合入放行条件。

---

## PR #277

VERDICT: REJECT

PR #277 的 CI 检查全绿，Compose 首装口令校验/透传、`SetupEnvironment::connectDbal()` 的 MySQL TLS `driverOptions` 修复以及 `StdoutLogCap` 分块修剪与跨进程锁均已基本闭环，但复核仍发现 **3 项 P1 阻断缺陷**，需修复后再放行：

### 阻断项（P1）

1. **`SECURITY.md` 第 75–76 行 — 残余私有附件静态直出指引**
   - **缺陷原因**：安全边界章节仍写明“上传文件默认放在 Web 根之外的 `server/runtime/files`；如启用静态直出，必须使用仓库模板中的只读 alias 并禁止脚本执行”。这与本 PR 已删除 `/uploads/` 只读 alias 并明确禁止将 `server/runtime/files` 公开直出的口径直接冲突，安全策略文档中仍残留误导性直出指引。
   - **最小验收标准**：将 `SECURITY.md` 第 75–76 行改为与 `DEPLOYMENT.md` / `docs/deploy-production.md` 一致的口径——私有附件一律经 `/api/admin/v1/files/{file_id}/download` 鉴权下载，禁止为 `server/runtime/files` 或 `/uploads/` 配置公开静态直出；升级旧配置须先移除原有 `/uploads/` `location`/`alias`。

2. **`server/plugin/sandadmin/src/Infra/Log/SizeRotatingFileHandler.php` 第 152–166 行（`closeStaleStream()`） — PHP statcache 导致多进程旧 inode 句柄漏关、容量上限被击穿**
   - **缺陷原因**：第 157 行调用 `@stat($this->url)` 前未调用 `clearstatcache(true, $this->url)`。同一 worker 在上一轮 `rotateWhenOversized()`（第 175–176 行）调用 `is_file()`/`filesize()` 后，PHP 进程内 statcache 已缓存旧活动文件的 inode；当其他 worker 完成轮转并创建新文件后，本 worker 再次进入 `closeStaleStream()` 时 `@stat($this->url)` 命中旧缓存，导致 `$pathStat['ino'] === $streamStat['ino']` 误判为未轮转，继续通过旧 `$this->stream` 向已归档（甚至已被 `pruneOverflowFiles()` 删除）的旧 inode 持续写入，击穿单文件 `maxBytes` 容量上限。
   - **最小验收标准**：在 `closeStaleStream()` 调用 `@stat($this->url)` 前显式执行 `clearstatcache(true, $this->url)`；补充跨进程（或双实例并发）轮转回归测试，验证 Worker B 轮转后 Worker A 下一次写入确实切换至新活动文件且已归档文件字节数不再增长。

3. **`docker-compose.prod.yml` 第 191 行（`mysql84.healthcheck.test`） — 未加引号的 `MYSQL_PWD` 在含空白口令下触发 shell 词拆分**
   - **缺陷原因**：`test: ["CMD-SHELL", 'MYSQL_PWD=$${MYSQL_PASSWORD} mysql ...']` 中 `$${MYSQL_PASSWORD}` 未加双引号。本 PR 明确支持口令包含空白字符且不裁剪；当 `SAND_DB_PASSWORD` 含空格或首尾空白时，`sh -c` 会对变量展开进行词拆分，将空格后的片段当作命令执行，导致 `mysql84` 健康检查失败（`--wait` 阻塞超时）或意外执行口令中的词。
   - **最小验收标准**：改为 `MYSQL_PWD="$${MYSQL_PASSWORD}"`（用双引号包裹变量赋值），并确保含空格/首尾空白口令下 `mysql84` 健康检查与 `setup-install.sh` 全链路一致通过。

### 顺带建议（非阻断 P2，建议一并清理）

- **`docs/deploy-production.md` 第 11 行**：支持矩阵表格仍残留“当前首装受第 3 节已知内核边界限制”，但第 3 节与代码已闭环 MySQL TLS `verify-full` 首装，建议同步删除该过时描述。
- **`server/plugin/sandadmin/src/Infra/Log/SizeRotatingFileHandler.php` 第 215–220 行**：`pruneOverflowFiles()` 对传给 `glob()` 的文件名使用 `preg_quote()`，若日志基名含 `.` 等字符会导致 `glob()` 匹配不到历史文件，建议改用 `scandir()` + 正则过滤（与 `LogFileCleaner` 保持一致）。

---

## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/265	Devin fixed all 2 findings
dependency-audit	pass	1m9s	https://github.com/supdger/sandadmin/actions/runs/51311892574/job/158512934688	
dependency-audit	pass	1m16s	https://github.com/supdger/sandadmin/actions/runs/51311904178/job/158512976998	
mysql-integration-mysql8.4	pass	3m52s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512936011	
mysql-integration-mysql8.4	pass	5m19s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975877	
phpstan	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512935372	
phpstan	pass	25s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975738	
phpunit	pass	20s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512935835	
phpunit	pass	20s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975869	
postgres-integration-pg15	pass	2m55s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512935905	
postgres-integration-pg15	pass	2m42s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975737	
postgres-integration-pg17	pass	2m51s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512936198	
postgres-integration-pg17	pass	3m11s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975745	
security-regression	pass	12s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512935874	
security-regression	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975647	
test-integrity	pass	12s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512935897	
test-integrity	pass	15s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975715	
快档：pre-merge --fast（本地同一套门禁）	pass	3m26s	https://github.com/supdger/sandadmin/actions/runs/51311892640/job/158512936034	
快档：pre-merge --fast（本地同一套门禁）	pass	4m15s	https://github.com/supdger/sandadmin/actions/runs/51311904262/job/158512975110	
```

=== RUN COMPLETE ===
