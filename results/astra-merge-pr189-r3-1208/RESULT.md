# 第二步统一整合 PR #189 Astra 6.2 最终审放结果（r3）

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

PR #189 在 `2c459a0f` 不放行。**第 1 项存在已复现的宿主故障，第 7 项仍缺少能单独验证 TOAST 容量的断言。** 固定 HEAD 的 GitHub 检查快照为 16/16 成功。

1. **插件身份与三入口：阻断。** 真库用例确实验证了 HTTP、任务、文件各 3 条观测事件、各 1 次越权拒绝及日志脱敏。但 HTTP 和文件入口仍接受调用者传入的插件名与回调，仓内未找到生产路由调用这两个入口。任务身份也取自处理器自报的插件名。另经只读实测，同一进程级连接注册表连续两次调用 `BizKernel::fromRegistry()`，首次成功，第二次抛出“连接注册表已绑定宿主插件账本，禁止替换”。测试始终注入同一个 `MemoryPluginRegistry`，掩盖了默认装配每次新建账本对象的问题。[HTTP 装配](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/src/Http/BizKernel.php:68) · [任务签发](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/src/Task/TaskExecutor.php:83) · [三入口测试](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php:138)
2. **缓存缩集与 Redis 故障：通过。** 同版从 A+B 缩到 A 后，数据库兜底用例断言新 A 可读，旧摘要和新摘要下的 B 均不可读。Redis 测试只分配一次端口，实际停服、确认端点不可达，再原端口恢复；故障期检查回源次数和数据库锁行数，恢复后检查 Redis 命中。[缩集断言](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Cache/CachePrewarmTest.php:347) · [Redis 停启](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Cache/RedisCacheFailureTest.php:151)
3. **慢档迁移库：配置通过，运行待证。** PG15、PG17、MySQL 8.4 均配置独立迁移库，连接成功后将 `SAND_MIGRATION_TEST_DB_URL` 写入 `GITHUB_ENV`，随后运行包含两组迁移测试的 PHPUnit 套件。此前因缺 URL 而整类跳过的条件已消除。该 HEAD 的 16 个检查中没有慢档作业，不能据此确认慢档三槽已实际执行。[慢档配置](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/.github/workflows/merge-gates-slow.yml:179)
4. **回退窗口：通过。** 用例实际调用 `downgrade('host', '0007')`。异账号分别在 `0009` 锁表、`0008` 节点表持排他锁期间发起读取。只捕获 DBAL 异常并核对超时原因，读取成功会在捕获块外判失败。[回退窗口用例](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Migration/RemainingMigrationTest.php:174)
5. **回档与高水位：通过。** 测试真实导出并恢复业务库的节点登记表。恢复后分别读出库内旧水位和独立文件见证保留的高水位，第二个领取命令断言收到 `WatermarkLost`。[回档用例](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php:168)
6. **PG17 TLS：通过。** 成功代理会话执行 `SHOW server_version_num`，与作业期望主版本比较。显式指定镜像也会走这条核验路径，查询失败、版本非法或不符都会抛错。本轮另以 CLI 实测，指定 `postgres:17` 且缺少目标库 URL 时，镜像选择当场报错。[版本探测与代理核验](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Support/TlsProxyHarness.php:188)
7. **分区与 TOAST 容量：部分通过。** 分区用例以实测字节数减一设阈值，并核对 `probe` 返回的 `BYTE_LIMIT_EXCEEDED`。TOAST 用例也写入了真实大字段，但阈值仅为主堆大小，而探测比较的是表与索引之和。主键索引单独就足以触发拒绝。须把阈值设在包含主表及其索引、尚未计入 TOAST 的容量上，才能证明漏算 TOAST 会使测试失败。[阈值与断言](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Infra/Migration/OnlineChangeProbeTest.php:282) · [探测比较值](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/tools/check-db-change.php:607)
8. **部门删除并发：通过。** `deleteCheck()` 首次读到版本 1 后、返回前，第二连接提交更新。用例确认库内版本已为 2、预检仍返回 1，携版本 1 删除得到 `409 / STALE_VERSION`，更新后的部门仍存在。[双连接用例](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/repo/server/tests/Integration/Module/Org/DeptVersionTest.php:198)
9. **范围与 CI：通过。** 对照 `origin/main` 核查全部 370 个差异路径，未触碰 `pet_retail`、进销存业务、旧 `sand-package` 或双库正式 `0001–0007` SQL。唯一同名 `0007` 为测试夹具。固定 HEAD 快照含 14 个 `merge-gates`、2 个 `dependency-audit`，全部 `COMPLETED / SUCCESS`。本轮实时 GitHub 查询的联网审批请求失败，未取得额外作业日志，也未在本地重跑有状态矩阵。[固定 HEAD 检查快照](/Users/supdger/agent-work/assistant/astra-merge-pr189-r3-1208/prs/pr-189.meta.txt:1)

主审实录为 `gpt-6.2-astra / high / openai`。子任务 `astrahigh__identity_cache`、`astrahigh__migrations_probe`、`astrahigh__restore_tls_dept` 均请求并实际使用 `gpt-6.2-astra / high`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
