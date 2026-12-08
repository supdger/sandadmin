# 第二步 8 张单 Neon 整合收口结果

- 整合分支：feat/step2-unified-1208（HEAD: 660de2cf）
- 整合 PR：https://github.com/supdger/sandadmin/pull/189
- Neon 退出码：0

## Neon 报告

正在等待本地全套快档门禁（`tools/pre-merge.sh --fast`）执行完成，完成后即可核对结果、提交推送并创建统一的整合 PR。
正在运行完整的 `tools/pre-merge.sh --fast` 复检，完成后将立即提交并推送分支、创建统一的整合 PR。
已完成第二步数据库底座 8 张候选 PR（`#167`–`#174`）的一次性整合收口，推送至分支 `feat/step2-unified-1208` 并创建了统一整合 PR（未合并）。

### 交付结果
- **统一整合 PR**：https://github.com/supdger/sandadmin/pull/189
- **最新 Commit SHA**：`660de2cfe5227bad9876a012ed2a68cc3f5cf00a`
- **红线核验**：未触碰 `pet_retail`、进销存、旧 `sand-package`，已封存的 `0001`–`0007` 双库 SQL 文件逐字节未变（`git diff --exit-code` 核验通过）。

### 冲突与阻断项清零情况
- **3 处跨单结构性冲突：全部闭环**
  1. **MySQL `0008` 节点表列宽**：已按定稿 §3.2 统一为 `id int`、`node_id smallint`，同步修正 `IdNodeMigrationTest` 与双库结构清单。
  2. **唯一迁移器、CLI 与结构清单**：合拢 `#168/#169/#172/#173` 到唯一迁移器与 CLI，并在干净 PG15 / MySQL 8.4 参考库上重新采集了完整覆盖 `0000`–`0011` 的双库 `schema-contract.json`。
  3. **发号 CLI 与雪花租约兼容（`#170 + #171`）**：已彻底删除 `CliSnowflake.php` 并清理 `TaskCli.php`、`tools/package-ops` 中的独立发号路径，消除组合 `TypeError`，纯运维 CLI 不再占节点。
- **8 张单剩余阻断项：全部清零**
  - `#167 / #168`：`0008` 与 `0009` 接入统一 down 门禁，MySQL 先验 `PROCESS` 全局权限（无权即 fail-closed 拒绝），PG `ACCESS EXCLUSIVE NOWAIT` / MySQL `LOCK TABLES ... WRITE` 持锁复核直至删表完成，堵死迟到连接时间窗。
  - `#169`：收口 `PluginConnectionIdentity` 为仅由内核 `PluginExecutionScope::execute()` 签发与自动吊销；命名迁移连接强制核对实测服务端物理身份（`server_id`、写主、库名、schema）；整合 DBAL/PDO 观测通道确保只计一次。
  - `#170`：`IdNodeRepositoryTest` 改用正式迁移建表与真实校验和账本，竞争 worker 改为 `proc_open` 双独立进程真实并发领取，补齐迟到续租/释放、见证冻结与不安全 TLS 拒绝用例。
  - `#171`：`LegacyIdPolicy` 补齐生产环境 Ed25519 可信签核验签，整改 3 处 SQL 拼接为字面量 SQL + PG `pg_sequences` 通过 `RawSqlRule` 与 PHPStan。
  - `#172`：预热入口按全量规范化载荷摘要严格核对 `dataset_digest`，激活哨兵写入 `batch_id` 与 `approved_key_digests` 根治同版本缩集残留可读漏洞，长批改为到期前提前续租，`RemainingMigrationTest` 移除自建自删库改用预分配隔离目标。
  - `#173`：`TlsProxyHarness` 随矩阵动态选择 PG15 / PG17 / MySQL 8.4 镜像，负例测试在同一代理下先做正确证书成功对照并精确断言握手阶段拒绝。
  - `#174`：修复 `tools/pre-merge.sh --full` 先解析唯一 `PRE_MERGE_DB` 再执行 `--probe` 的顺序 Bug；修复坏计划提前退出误报 `target_verified=true`；修复 MySQL 外键同类型不同字符集无显式 `COLLATE` 漏报；结构摘要补齐 FK/CHECK，PG 容量改用 `pg_table_size` 计全 TOAST 并补真实分区与 TOAST 集成测试。

### 本地检查结果与 CI 待确认项
- **本地全套快档门禁**：`bash tools/pre-merge.sh --fast` **全部 16 道门禁通过（退出码 0）**，含 `check-db-schema`（0 issues）、`typephp_check`（0 FAIL）、PHPStan level max（0 errors）、deptrac（0 violations）、命名与基线只减不增、前端三道检查、以及 PHPUnit 单元测试 **1575 tests / 9839 assertions 全绿**。
- **本地双库真库集成实测**（临时 Docker `postgres:15` 与 `mysql:8.4`，测完已清理）：`RemainingMigrationTest`、`IdNodeRepositoryTest`、`CachePrewarmTest`、`OnlineChangeProbeTest` 在 PG15 与 MySQL 8.4 上 **各 18 tests 全部通过**。
- **需在 GitHub Actions 矩阵中最终确认**：PG15 / PG17 / MySQL 8.4 全量集成测试套件（含 PG17 TLS 代理、真实 Redis 停机故障演练及改动行覆盖率门禁）。

=== RUN COMPLETE ===

=== RUN COMPLETE ===
