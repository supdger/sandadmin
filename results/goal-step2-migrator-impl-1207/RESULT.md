# Step 2 切片 1 迁移器一致性施工结果

大白话结论：PR 已开出为 https://github.com/supdger/sandadmin/pull/168 ，当前是“宁可拒绝迁移也不假装安全”的 fail-closed 草稿，不是可合并实现。已实现迁移意图、人工结案、down 门禁、严格 CLI、结构清单核验壳和部分单元测试；本地 `tools/pre-merge.sh --fast` 已全部通过，PHPStan 0 错误，unit 1342 tests / 9506 assertions 通过。GitHub 快档、phpunit、phpstan、security-regression、dependency-audit 已通过，但 PG15、PG17、MySQL 8.4 集成门禁失败：schema contract 仍是未获授权参考库证据的 `complete:false` 草稿，CLI 也要求 test 环境才使用 `SAND_TEST_DB_URL`。独立 reviewer 结论是 **REJECT**，核心原因包括 reconcile 未复核原文件/清单/计划摘要、fresh upgrade 会错误预检后续版本中态、结构探针与清单证据不足、MySQL baseline 结案原子性不符合契约、集成测试仍保留旧协议和自动建删库。

## 交付与证据

- PR：https://github.com/supdger/sandadmin/pull/168 （ready，不合并）
- 分支/提交：`feat/step2-migrator-consistency-1207` / `2dc0375ee27508f065d652159a282493ec9ddfde`
- 已发布迁移 SQL：`0001–0007` 双库文件无 diff。
- 本地验证：`tools/pre-merge.sh --fast` exit 0；PHPStan 0 errors；unit 1342 tests / 9506 assertions，有 1 个 PHPUnit deprecation。
- CI：快档 pass；`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4` fail。失败真实暴露契约缺口，没有用 skip 或伪造绿掩盖。
- 本地双库回归未跑：本机没有预授权空库 `SAND_TEST_DB_URL`，也没有 `/etc/sandadmin/migration-test-targets.json`；未连接或修改任何真实数据库。
- reviewer：独立逐条审查 §2 后 **REJECT**，完整意见见会话记录；最关键必改项是其报告第五节 1–13 条。

## 当前主要未完成/阻断

1. 两份 `schema-contract.json` 仍是非空版本 `complete:false` 的阻断草稿；必须由授权干净参考库导出并独立审定。
2. `upgrade()` 目前对所有 pending 文件提前断言中间前态，fresh `0000→多版本` 逻辑上无法通过。
3. 结构探针只覆盖表和少数字段，远未达到 §2.7 元数据范围；额外对象可能被 expected-key 过滤漏检。
4. `reconcile` 未复核原文件 checksum、manifest hash、plan hash、原账本边界和恢复点。
5. abort 结案会写满 completed_steps，破坏真实进度证据；`markError` 条件写不够严格。
6. MySQL legacy baseline 接管的 DDL 隐式提交破坏了“账本更新与结案同事务”的保证。
7. CLI 布尔开关、status/diagnose 开放意图退出码、锁释放未知映射、reconcile down 目标来源仍需修正。
8. `MigrationRunnerTest` 仍是旧协议并自动建删库；§2.12 大部分必测用例缺失。
9. `DEPLOYMENT.md`、`server/README.md` 尚未更新。

## 命名检查 WARN 说明

最终 diff 命名检查无 FAIL。WARN 主要是 `$actual`/expected-actual 成对变量、`$finalState` 状态机终态、`isMysqlDataStatement` 中契约术语 data statement；这些属于结构比对/状态机/契约术语语境，暂未机械改名以免反而降低可读性。

## 待申请收费模型

后续应申请 Sol/付费模型做只读独立复核的重点是：迁移意图状态机与条件写正确性、PG/MySQL 提交边界与失败矩阵、reconcile 证据链、双库 schema-contract 元数据指纹、MySQL DML 回执原子性、生产 down 门禁与物理会话/写主身份绑定、全部恢复矩阵测试设计。此次免费 SWE 实现已暴露多处状态机/双库故障恢复语义缺口，不能视为可上线设计。

=== RUN COMPLETE ===
