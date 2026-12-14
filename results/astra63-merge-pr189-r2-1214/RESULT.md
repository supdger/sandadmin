# 第二步统一整合 PR #189 Astra 6.3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**裁决：REJECT（1 项 P1 阻断）**

- PR #189：`feat/step2-unified-1208`
- HEAD：`4376a63e796c1efe2b0db10b7da2ef7ae7348ab7`
- 基线：`fc085b52313171b4d633d0f0e27797ec7647c515`
- 合并状态：OPEN / MERGEABLE，无冲突。

### 一、必须修复项

**P1：数据库目标校验失败后仍可能执行破坏性集成测试。**

`tools/pre-merge.sh:65–99,141–151,251–255` 的 `fail()` 仅记录失败，未终止执行。

- `--full` 缺失或传错 `PRE_MERGE_DB` 时，仍可能使用继承的 `SAND_TEST_DB_URL` 执行全套 PHPUnit。
- 两个数据库目标冲突时，报告失败后仍覆盖配置继续执行。
- `server/tests/Integration/Infra/Lock/DatabaseLeaseLockTest.php:34–51` 会直接清空锁表和缓存表，存在误写其他数据库的风险。

该问题在合并前已存在，相对 `origin/main` 构成安全回归。

**修复要求：** 数据库配置缺失、非法或冲突时立即非零退出。补充回归测试，证明异常配置不会启动数据库探针及集成测试，合法唯一目标仍正常执行。

### 二、核心架构与安全核验

| 核验项 | 结论 | 关键证据 |
|---|---|---|
| 迁移物理身份 | 通过 | `.github/workflows/merge-gates-slow.yml:118–163` 保留 `DB_MIGRATION_SERVER_ID` |
| 常驻状态豁免 | 通过 | `server/phpstan/ResidentStateRule.php:45` 仅新增注释 |
| 0008/0009 回退 | 通过 | `server/src/Infra/Migration/MigrationRunner.php:670–783,886–978` 保留双库锁表、消费者及零行复查 |
| 插件执行隔离 | 通过 | `server/src/Infra/Db/Connection/PluginExecutionScope.php:69–188` 保留登记校验和身份吊销 |
| 命名迁移连接 | 通过 | `server/src/Infra/Db/Connection/NamedMigrationConnectionProvider.php:54–140` 保留独立连接及目标校验 |
| 雪花租约见证 | 通过 | `server/src/Infra/Id/IdNodeCommand.php`、`LeasedSnowflake.php` 保留见证确认与失败熔断 |
| 部门乐观锁 | 通过 | `server/src/Module/Org/DeptService.php:114–160`、`DeptDeletion.php:45–69` 保留版本比对及冲突拒绝 |
| 双库结构契约 | 通过 | `server/database/migrations/{,mysql/}schema-contract.json` 合并前后完全一致，42/42 份 SQL 摘要匹配 |

### 三、依赖与范围红线

- `server/composer.lock` 仅涉及 5 个生产依赖升级、新增必要传递依赖 `symfony/polyfill-time` 及 Composer 元数据变化。开发依赖未变，审计两次通过。现有材料不足以证明每个版本均为最低安全版本。
- 双库正式 `0001–0007` 共 22 份 SQL 逐字节一致。
- 未触及 `pet_retail`、进销存业务及旧 `sand-package`。
- 未发现为凑绿而跳过测试。数据库方言分组仍由对应矩阵覆盖。

### 四、CI 核验

`prs/pr-189.meta.txt` 与 HEAD 一致，**18/18 SUCCESS**。

PG15、PG17、MySQL 8.4、`pre-merge --fast`、PHPUnit、PHPStan、security-regression、test-integrity、dependency-audit 全部通过。

快档未覆盖上述 `--full` 异常配置路径。慢档未包含在本次 PR 检查快照中。

**最终决定：暂缓合入，修复 P1 后复审。** 本轮仅执行只读审查，未修改代码或执行数据库操作。

模型记录：主 Agent `gpt-6.3-astra / high / openai`。子任务 `astrahigh__schema`、`astrahigh__runtime`、`astrahigh__gates` 请求及实际记录均为 `gpt-6.3-astra / high`，provider 均为 `openai`。

=== AUDIT REPORT END ===
=== RUN COMPLETE ===
