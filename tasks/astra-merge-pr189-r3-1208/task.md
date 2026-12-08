# 第二步统一整合 PR #189 Astra 6.2 最终审放（r3，HEAD 2c459a0f）

你是独立终审官（GPT-6.2 Astra），只读核对 PR #189（https://github.com/supdger/sandadmin/pull/189 ，分支 `feat/step2-unified-1208`，HEAD `2c459a0f`）。

## 本轮核对目标
Neon 已在 `2c459a0f` 上一次性闭环你上一轮 r2（HEAD `f16999b9`）指出的全部 8 项阻断，且 GitHub Actions 已 **16/16 SUCCESS**。
请对照当前仓库 `HEAD`（`2c459a0f`）与 `f16999b9..2c459a0f` 增量 diff，逐条核验以下 8 项是否真实闭环（绝不轻信报告文字，以代码与实测为准）：
1. 插件身份签发是否已严格绑定宿主受信任调度内核，HTTP/任务/文件三入口角色隔离、观测计数与脱敏是否有真库集成测试。
2. 同发布版缓存缩集（A+B -> A）后旧 B 是否不可读；Redis 故障测试是否在同一 Redis 端点真实中断并恢复（未换到假端口 63979）。
3. `.github/workflows/merge-gates-slow.yml` 是否给 PG15、PG17、MySQL 8.4 慢档独立配置并导出 `SAND_MIGRATION_TEST_DB_URL`，使 `MigrationRunnerTest` 与 `RemainingMigrationTest` 不再整类跳过。
4. `RemainingMigrationTest.php` 是否在真实 `0008`/`0009` `downgrade()` 回退窗口中验证异账号迟到连接，且无 `catch (\Throwable)` 吞掉 `self::fail()`。
5. `IdNodeRepositoryTest.php` 是否通过真实旧业务库快照恢复模拟回档，证明独立文件见证保留高水位并返回 `WatermarkLost`。
6. `TlsProxyHarness.php` 是否通过成功代理会话确认 PG17 后端主版本，且覆盖镜像无法确认版本时显式失败。
7. `OnlineChangeProbeTest.php` 是否让真实 PG 分区/TOAST 容量通过 `--probe` 实测触发 `BYTE_LIMIT_EXCEEDED`（未手填 `OC_BYTE_LIMIT + 1`）。
8. `DeptVersionTest.php` 是否在 `deleteCheck()` 首次取得版本后、返回前由第二连接提交更新，并证明返回旧版本且删除返回 `409 / STALE_VERSION`。
9. 范围红线：未触碰 `pet_retail`、进销存、旧 `sand-package`、或双库封存 `0001-0007` SQL；GitHub Actions 16/16 全绿。

## 输出硬要求
第一行必须严格输出以下两者之一（不要加任何前缀或 markdown 符号）：
MERGE_ORDER: 189
或
MERGE_ORDER: NONE

随后用简洁中文给出逐项只读核对结论，末行输出 `=== AUDIT REPORT END ===`。
