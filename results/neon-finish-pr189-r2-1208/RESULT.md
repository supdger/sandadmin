# Neon 啃透 PR #189 剩余 8 项结果

- 分支：feat/step2-unified-1208（HEAD: 2c459a0f）
- Neon 退出码：0

## Neon 报告

等待 `pre-merge.sh --fast` 与 PG15 真库集成测试完成。
等待 `pre-merge.sh --fast` 以及 PG15 / MySQL 8.4 双库集成测试执行完成。
已提交并推送至 `feat/step2-unified-1208`（`76c1f181`），正在等待 GitHub Actions PR #189 全部 16/16 项门禁执行完成。
已修复 `naming_check` 词数命名问题并推送至 `feat/step2-unified-1208`（`2c459a0f`），正在等待 GitHub Actions PR #189 全部 16/16 项门禁转绿。
已在 `feat/step2-unified-1208`（PR #189，HEAD `2c459a0f`）上一次性闭环 Astra 6.2 终审指出的全部 8 项阻断，未新建 PR、未合并 PR：

1. **#169 插件身份签发绑定宿主调度**：将 [PluginExecutionScope.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Infra/Db/Connection/PluginExecutionScope.php#L20-L87) 与 [ConnectionRegistry.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Infra/Db/Connection/ConnectionRegistry.php#L108-L145) 的令牌签发与域绑定严格收口到宿主受信任调度内核，移除 `BizKernel::pluginExecutionScope()`，在 HTTP（[BizKernel.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Http/BizKernel.php#L98-L145)）、任务（[TaskExecutor.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Task/TaskExecutor.php#L78-L94) / [TaskRuntime.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Task/TaskRuntime.php#L75-L118)）、文件（[FileRuntime.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Application/File/FileRuntime.php#L101-L146)）三入口绑定当前插件主体，并在 [ConnectionRegistryIntegrationTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Db/ConnectionRegistryIntegrationTest.php#L129-L396) 补齐三入口角色隔离、观测计数与脱敏真库集成测试。
2. **#172 同发布版缓存缩集与真实同端点 Redis 故障**：[PreparedCacheKey.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Infra/Cache/PreparedCacheKey.php#L77-L96) 激活哨兵改为按 `release_version` 维度唯一寻址，[FallbackCache.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Infra/Cache/FallbackCache.php#L50-L118) 严格核验 `release_version` + `dataset_digest` + `approved_key_digests`，[CachePrewarmTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Cache/CachePrewarmTest.php#L344-L385) 补齐同发布版 `A+B -> A` 缩集后旧 B 不可读集成测试；[RedisCacheFailureTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Cache/RedisCacheFailureTest.php#L31-L249) 移除 `63979` 伪造端口，改为在同一真实回环端点上停机与重启恢复。
3. **慢档迁移测试不再跳过**：[merge-gates-slow.yml](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/.github/workflows/merge-gates-slow.yml#L29-L94) 为 PG15、PG17、MySQL 8.4 三个矩阵槽增加独立预分配 `migration_db` 容器并导出 `SAND_MIGRATION_TEST_DB_URL` 与 `APP_ENV=test`。
4. **#167/#168 真实回退窗口异账号隔离**：[MigrationRunner.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Infra/Migration/MigrationRunner.php#L671-L681) 与 [RemainingMigrationTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Migration/RemainingMigrationTest.php#L166-L267) 在 `0009`/`0008` 实际 `downgrade()` 持排他锁窗口内协调异账号迟到连接介入，只捕获预期 `\Doctrine\DBAL\Exception` 锁超时异常，意外读成功直接判红。
5. **#170 独立见证真实业务库备份恢复回档**：[IdNodeRepositoryTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Id/IdNodeRepositoryTest.php#L168-L360) 改为真实 `pg_dump`/`psql`（严格匹配服务端主版本）与 `mysqldump`/`mysql` 导出与恢复旧快照，证明独立文件见证仍保有高水位且重领返回 `WatermarkLost`。
6. **#173 PG17 代理会话实测主版本**：[TlsProxyHarness.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Support/TlsProxyHarness.php#L123-L265) 移除 `SAND_TLS_PG_IMAGE` 提前返回旁路，通过成功 `good` TLS 代理会话实测 `SHOW server_version_num` 主版本并在无法确认或不符时显式失败。
7. **#174 真实容量越阈 `--probe` 断言**：[check-db-change.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/tools/check-db-change.php#L493-L654) 支持向下收紧临时字节阈值，[OnlineChangeProbeTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Infra/Migration/OnlineChangeProbeTest.php#L182-L304) 在真实 PG 分区、PG TOAST 与 MySQL 分区表上由 `--probe` 实测分支独立触发并断言 `BYTE_LIMIT_EXCEEDED`。
8. **#188 删除预检真双连接交错用例**：[DeptDeletion.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Module/Org/DeptDeletion.php#L34-L103)、[DeptService.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/src/Module/Org/DeptService.php#L181-L190) 与 [DeptVersionTest.php](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/server/tests/Integration/Module/Org/DeptVersionTest.php#L192-L230) 在首次读取预检版本后、`deleteCheck()` 返回前由第二连接提交更新至版本 `2`，断言返回旧版本 `'1'` 且随后删除返回 `409 / STALE_VERSION`。

### 验证与交付产物
- 本地 `tools/pre-merge.sh --fast`、`vendor/bin/phpstan analyse`、`vendor/bin/phpunit` 及 PG15/MySQL 8.4 双库集成测试全部通过。
- GitHub Actions PR #189（`2c459a0f`）**16/16 checks 全部转绿**。
- 详细记录与行号对照已写入 [RESULT.md](file:///Users/supdger/agent-work/assistant/neon-finish-pr189-r2-1208/repo/RESULT.md)（末行已输出 `=== RUN COMPLETE ===`）。

=== RUN COMPLETE ===
