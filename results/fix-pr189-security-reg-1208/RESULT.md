修复完成：`76124ca6` 以 `DeferredPluginRegistry` 延迟账本消除启动冻结期的数据库配置解析，回归 baseline 注释已声明的「冻结只建对象不触库」设计。
独立验收 7/7 通过：安全响应头脚本、pre-merge --fast、单元/PG15 集成测试、命名自查全部本地实跑退出码 0；推送为 fast-forward 普通推送，PR #189 保持 OPEN 未合并。
安全语义未削弱：账本实例身份冻结、预绑 fail-closed、防替换测试覆盖完整且通过，配置缺失时真实读写仍抛 `ConnectionAccessException` 拒绝执行。

## 验收明细（dv-verifier 独立复核，未参与实现）

- 仓库：`supdger/sandadmin`；分支 `feat/step2-unified-1208`；候选 `76124ca67898739e680d97e8931dd84cb027ce7a`，parent 经核验为 baseline `153f7b38`。
- 完整逐项证据见同目录 `RESULT.verify.md`。

| 验收项 | 命令（实跑） | 退出码 | 结果 |
| --- | --- | --- | --- |
| 1 安全响应头 | `bash tools/assert-security-headers.sh` | 0 | webman 19107 正常监听（baseline 失败点消除），3 目标 × 7 头 21/21 PASS |
| 2 pre-merge fast | `bash tools/pre-merge.sh --fast`（两遍） | 0 | 16 门禁步骤无 FAIL；PHPUnit unit 1618 tests / 10091 assertions OK；「全部门禁通过」 |
| 3 单元测试 | `vendor/bin/phpunit --filter ConnectionRegistryTest` | 0 | 44 tests / 198 assertions OK |
| 4 PG15 集成 | `SAND_TEST_DB_URL=pgsql://…@127.0.0.1:15432/sand_test vendor/bin/phpunit --testsuite integration --filter ConnectionRegistryIntegrationTest` | 0 | 5 tests / 137 assertions OK；库实为 PostgreSQL 15.20 |
| 5 命名自查 | `python3 tools/naming_check.py code` 精确命令可执行退出 0 但空跑；有效口径 `code <三文件>` 与 `code --diff -`（diff 153f7b38..HEAD）均退出 0 无 FAIL/WARN | 0 | 通过（口径差异已如实记录） |
| 6 推送/PR | `git ls-remote` / reflog / `gh pr view 189` | — | 远端=76124ca6；push 凭据 `153f7b38..76124ca6` fast-forward 无 force 迹象；PR #189 OPEN、未新建未合并 |
| 7 安全语义 | diff + 代码路径审查 | — | 见下 |

## 安全语义独立判断要点

- 冻结的安全不变量是账本对象身份（`usesRegistry` 为 `===` 实例比对，`PluginExecutionScope` readonly 持有），不是启动期完成数据库 I/O；baseline `153f7b38` 自己的 `bootstrap.php:73` 注释已写明「冻结只建对象不触库」，原 `new DbalPluginRegistry($this->host())` 触库恰是违反该设计的 bug。
- `DbalPluginRegistry` 无实例级可变状态，per-call 新建是无状态委托（与 `BizKernel/TaskRuntime/FileRuntime` 既有惯例一致），不进 `usesRegistry` 比对链，无身份/替换漏洞。
- 配置不完整时首次真实读写经 `host()` 抛 `ConnectionAccessException`，`assertInstalled` 随之拒绝——fail-closed，有新增测试 `testDeferredHostLedgerFailsClosedWhenDatabaseConfigIsIncomplete` 直接覆盖。
- 重复冻结幂等、三预绑负例（账本/登记表/工厂）、冻结后换绑拒绝、bootstrap 时序断言等测试均在且 44/44 通过。
- 仅记录（非本 diff 引入，不阻塞）：`host()` 与两个账本类为 public，进程内代码本就可自行构造账本直连插件表，属既有进程内信任模型限制，本 diff 未扩大。
- 旁证：CI `merge-gates` run 48237560439（76124ca6）success，baseline run 48233401693 failure。

## 未验证范围

未跑 `--full` 慢档与 MySQL 矩阵（要求仅 --fast）；未做前端界面级操作（diff 不涉及前端）；baseline 失败复现采信实现方留存的复现证据作为背景。

=== RUN COMPLETE ===
