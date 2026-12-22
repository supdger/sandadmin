你是 SandAdmin 1.x 核心开发工程师（当前正在 `supdger/sandadmin` 仓库的 `feat/1x-n01-lifecycle-db-schema-1221` 分支，对应 PR #251）。

请严格阅读仓库根 `AGENTS.md` 与 `contract/api-conventions.md:220–221`，并一次性闭环修复以下 **GPT Sol 独立终审（`gpt-6.2-sol` high）** 查出的全部 4 项 P1 问题（内核文件路径相对于 `server/plugin/sandadmin/`）：

1. **历史回填已进入迁移，启停证据未闭环**
   - 现状：`src/Infra/Migration/MigrationRunner.php:682–701,752–755` 在收紧七态约束前执行回填；双库 `database/migrations/{,mysql/}backfill/legacy_plugin_state_to_enabled.sql:8–36` 依赖成功的启停申请，但旧 PG 基线 `database/migrations/0001_baseline_1_0_0.sql:927–929` 和 MySQL 基线 `database/migrations/mysql/0001_baseline_1_0_0.sql:967–969` 均禁止这两类申请；`tests/Integration/Infra/Migration/MigrationRunnerTest.php:581–620` 在扩容后补造事件，并在调用升级前手工转换停用样本。
   - 修改要求：使用可追溯的旧版运行证据（例如旧版真实结构里的插件表、菜单/定时任务/配置/历史记录字段），明确无证据时的确定性映射规则（并写清注释与契约），从真实旧版基线结构（不手工改写停用样本、不在扩容后补造违背旧约束的事件）验证启用、停用、卸载及中断后的结案与幂等重试。

2. **运行读取一致，正常写入仍会启用停用插件**
   - 现状：`src/Module/Package/DbalPluginRegistry.php:53–65` 和 `src/Infra/Plugin/ScheduleClaim.php:28–40` 均只放行 `enabled`，但 `src/Module/Package/PackageOps.php:578–602` 的网页首装和升级直接写 `enabled`，`src/Module/Package/DbalPluginRegistry.php:68–99` 的共用登记也会重置启停状态。
   - 修改要求：严格按 `contract/api-conventions.md:220–221` 契约，网页首装落到 `disabled`，由独立启用步骤放行；升级及失败恢复保留原状态、期望状态和执行资格，绝不把已停用插件静默启用。补齐单测/集成测试锁定上述行为。

3. **对象 DDL 对齐，负例测试未提供有效断言**
   - 现状：`tests/Integration/Infra/Migration/MigrationRunnerTest.php:643–654` 的 `catch (\Throwable)` 会吞掉 `self::fail()`。
   - 修改要求：改为分别精确断言唯一键冲突与 CHECK 违规（例如捕获数据库异常而非 `AssertionFailedError`，或 `expectException` / 显式标志位），确保数据库意外接受非法输入时测试必然失败。

4. **D01 冻结清单范围仍由清单自报**
   - 现状：根目录 `tools/check-db-schema.php:803–818,819–868,946–962` 能拒绝缺失和坏 JSON，但以清单自报的范围决定需校验的冻结项。
   - 修改要求：在代码中独立硬编码锚定 D01 冻结范围 `0015–0040`、宿主续编号 `0041` 及双库完整冻结文件集合（PG/MySQL 各 52 份 up/down，共 104 份），并增加「清单自报范围与条目同时缩减」时的拒绝测试。
   - 严禁修改 `0015–0040` 冻结区 104 份文件的任何字节！

## 交付硬要求
- 在原分支 `feat/1x-n01-lifecycle-db-schema-1221` 上追加提交（`git commit -s` 带 DCO），**禁止 force-push，禁止新开 PR**。
- 提交前必须实跑并通过：`bash tools/pre-merge.sh --fast`、`php tools/check-db-schema.php` 及相关 PHPUnit 单元/集成测试（如本机无 Docker DB 服务则跑全部可跑测试并注明）。
- 全部通过后执行 `git push origin feat/1x-n01-lifecycle-db-schema-1221`，输出简明修复摘要与验证结果后结束。
