你是 SandAdmin 1.x 核心硬代码工程师（Gemini 4 Neon）。请在仓库 `supdger/sandadmin` 的现有分支 `feat/step2-unified-1208`（PR #189，当前 HEAD `f16999b9`）上，一次性彻底闭环 Astra 6.2 终审指出的最后 8 项阻断，不要新开 PR，不要合并 PR，不要提问：

1. **#169 插件身份签发绑定宿主调度（核心安全阻断）**：
   - `server/src/Infra/Db/Connection/PluginExecutionScope.php:21-51`、`ConnectionRegistry.php:105-114`、`BizKernel.php:86`：不要再让外部调用方直接传入注册表+插件名+回调就自行签发令牌；将插件身份令牌的签发权严格收口到宿主实际调度内核（如 `BizKernel` / 受信任调度器），在 HTTP、任务、文件三个入口真实绑定当前插件主体，并补齐这三个入口的角色隔离、观测计数与脱敏集成测试。
2. **#172 同发布版缓存缩集（A+B -> A）与真实同端点 Redis 故障**：
   - `server/src/Infra/Cache/PreparedCacheKey.php:69-77`、`CacheMaintenanceWorker.php:209-211`：同一发布版本从 A+B 缩到 A 时，撤销逻辑必须撤销该发布版本下所有旧摘要对应的激活记录，确保旧 B 不可再读；补同一发布版先预热 A+B 再缩到 A 后验证旧 B 不可读的真实集成测试。
   - `server/tests/Integration/Infra/Cache/RedisCacheFailureTest.php:99-115`：不要再改投端口 `63979` 伪造故障；改为在同一 Redis 端点上真实中断/停止再恢复，验证故障期零回源、零切换锁后端，恢复后正常工作。
3. **慢档迁移测试不再整类跳过**：
   - `.github/workflows/merge-gates-slow.yml:157-163`：在 PG15、PG17、MySQL 8.4 三个慢档矩阵槽中配置独立的预分配迁移库并向 PHPUnit 导出 `SAND_MIGRATION_TEST_DB_URL`，确保 `MigrationRunnerTest` 和 `RemainingMigrationTest` 真正执行（不再 skip）。
4. **#167/#168 真实回退窗口异账号隔离测试**：
   - `server/tests/Integration/Infra/Migration/RemainingMigrationTest.php:149-185`：不要手动加锁绕开 `downgrade()`，也绝不允许用 `catch (\Throwable)` 把 `self::fail()` 吞掉；改为在 `0008`、`0009` 实际 `downgrade()` 回退窗口内协调异账号迟到连接介入，只捕获预期数据库锁/拒绝异常，意外读成功必须直接判红。
5. **#170 独立见证真实业务库备份恢复回档测试**：
   - `server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php:168-180`：不要用 `UPDATE` 清空水位来模拟回档；改为真实导出旧业务库快照（如 `pg_dump`/`mysqldump`）并在推进水位后恢复旧快照，证明独立文件见证仍保有高水位、重新领取返回 `WatermarkLost`。
6. **#173 PG17 代理会话实测主版本与覆盖镜像严检**：
   - `server/tests/Support/TlsProxyHarness.php:183-211,268-288`：去掉 `SAND_TLS_PG_IMAGE` 提前返回的旁路，通过成功代理会话实测后端主版本，在 PG17 作业无法确认主版本（含覆盖镜像路径）时显式失败。
7. **#174 真实容量越阈触发 `--probe` 拒绝断言**：
   - `server/tests/Integration/Infra/Migration/OnlineChangeProbeTest.php:174-211`、`tools/check-db-change.php:603-611`：在真实 PG 分区与 TOAST 集成用例中，通过压低临时阈值或写入真实超阈字节数，由 `--probe` 实测分支独立触发并明确断言 `BYTE_LIMIT_EXCEEDED`（不是手填 `OC_BYTE_LIMIT + 1`）。
8. **#188 删除预检真双连接交错用例**：
   - `server/tests/Integration/Module/Org/DeptVersionTest.php:198-236`：将第二连接的更新提交放在首次取得预检版本之后、`deleteCheck()` 返回之前（借助同步钩子或事务交错点），断言返回旧版本且随后删除返回 `409 / STALE_VERSION`（若恢复旧的二次读版本缺陷该用例必红）。

硬红线：
- 禁止改动 `pet_retail`、进销存、已下线旧 `sand-package` 或双库正式迁移目录封存的 `0001-0007` SQL。
- 严禁跳过测试、放宽断言、用 `Fake`/`Stub` 顶替真实数据库/Redis，或新增 `ResidentStateRule` / `typephp-allow.txt` 豁免。
- 完成后运行本地 `tools/pre-merge.sh --fast`、phpunit、phpstan 全部通过后推送回 `feat/step2-unified-1208`，等待 GitHub Actions 16/16 全部转绿，在 `RESULT.md` 首段逐条列出 8 项修改文件路径、行号与实测结果，末行输出 `=== RUN COMPLETE ===`。
