# MCP P0 双核心 PR #279/#280 Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

两张 PR 各有独立的 P1 阻断项。两张分别与 `origin/main` 三方合并均无冲突。

## PR #279 · MCP 共享契约与预检

- **P1｜冷启动无法确认基线是最新发布版本。** `server/app/Mcp/Contract/ContractRegistry.php:71-100` 在已有历史时会拒绝调用方覆盖，但新实例会直接采用调用方传入的 `$publishedBaseline`。文档合法性和版本递增校验无法确认发布来源或最新版本。`server/tests/Unit/Mcp/Contract/ContractRegistryTest.php:140-179` 未覆盖新实例收到过期或被替换基线。**最小验收：**冷启动从可信发布历史取得最新基线，拒绝缺失、过期或被替换的历史，并补齐对应回归。
- **已核对。** 以可信基线为前提，多字段轮换、墓碑 ID 复用、`secret_never` 改名或移除注释后降级，以及指标引用均有拒收分支。PHP 预检拒绝标识符末尾换行、超过 63 字节，以及指标上限的非有限值和 `2^63` 边界。两个 Contract 测试类已纳入 PHPUnit，快慢门禁均显式执行。

## PR #280 · 本地开发 stdio MCP

- **P1｜迁移目录锁未保护版本号唯一性。** `server/app/Mcp/Dev/DevWriteGuard.php:134-140,171-176` 加锁后只检查完整目标路径。同目录同四位版本的不同升级文件可以先后写入，随后 `server/plugin/sandadmin/src/Infra/Migration/MigrationCatalog.php:39-53` 拒绝加载该目录。**最小验收：**同目录同版本的跨进程写入最多成功一次，合法的升级与回退文件仍能配对，并按正式迁移命名规则校验。
- **P1｜人工保存仍可能被覆盖。** `server/app/Mcp/Dev/DevWriteGuard.php:157-168,222-230` 在复核目标后直接替换文件，锁只覆盖使用同一协议的写入进程。**最小验收：**目标在复核后被人工保存，或父目录在提交前发生变化时，写入中止并保留人工内容及路径边界。
- **P1｜实际写入范围宽于公开规则。** `server/app/Mcp/Dev/PathPolicy.php:55-69` 按通用目录名和文件名标记判定生成区，允许登记 `docs/mcp-dev-kit/AGENT_GUIDE.md:74-83` 所列范围之外的目标。**最小验收：**登记和提交都按同一份生成区允许清单校验，清单外目标即使带生成标记也拒绝。
- **已核对。** 环境闸复用宿主 Dotenv，继承的生产环境优先否决。单独命中生产环境或发行标记时，CLI 分支写 stderr 并退出 `69`。发行标记与畸形 `.env` 同时存在时，当前解析顺序会先返回 `78`，也应纳入退出码回归。共享账本锁覆盖协作进程的复核、写入和入账，既有普通文件缺账本时拒写。只读探针实跑双库各识别 54 张表，均包含 `sand_system_role`，且无 `CREATE` 或 `ON` 假列。五个 Dev 测试类已纳入快慢门禁。

## 合入顺序

两种顺序的只读三方合并均在 `server/plugin/sandadmin/phpunit.xml.dist:12` 和 `.github/workflows/merge-gates.yml:132` 产生冲突。两张修复后若同时通过，可先合 **279**，再将 **280** 更新到新主干，保留两个 `unit` 测试目录和两段快门禁步骤后复审。任何一张先独立通过，都可单独合入。

新增 PHP 文件语法检查及 `git diff --check` 均通过。仓内缺少 Composer 依赖，本轮未实跑 PHPUnit、环境 CLI 或并发落盘测试。`./repo` 保持干净。

主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `solhigh__pr279`、`solhigh__pr280`、`solhigh__merge_order` 均请求 `gpt-6.1-sol / high`，实际均为 `gpt-6.1-sol / high / openai`。
=== RUN COMPLETE ===
