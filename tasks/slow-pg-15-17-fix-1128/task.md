【任务】修复主线慢档 PostgreSQL 15/17 检查失败并开未合并单（slow-pg-15-17-fix-1128）

本轮模型只用 swe-2-1-high。不要用 Fable、Fusion、Opus、Ultrafast。不要再用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。不要开总设计，不要开 Fable 或 Carbon。不要另开下级会话。

一、背景与目标

检查门禁 #81 已合入主线。主线当前 HEAD 为 f1e7c5c8bca4229e00e696d828ead2ab80d49520。合入后，慢档「PHPUnit 三库矩阵」里 PostgreSQL 15 和 PostgreSQL 17 两个工作在主线复跑失败，必须把这两条真正修好，不能把红灯登记成已知失败来藏掉。

本任务只做这一件事：从当前主线开新分支，修好慢档 PostgreSQL 15 和 17 的 PHPUnit 失败，本地能说明修法与验证后，开未合并改动单、不合。不要合并、不要发布、不要出生产包。不要把「第一批检查全部通过」写成已成立。不要启本机隔离测试库。

技术总监已定，且不必再问：
1. 不要用 known_failure（或同等「已知失败 / 允许失败」登记）把 PostgreSQL 15/17 的红灯藏掉。
2. 不要改 mysql-8.4、e2e 已经登记的允许失败。这两条在同一轮慢档里也会显示失败，那是已登记的允许失败，不在本单范围，不要顺手改掉它们的登记，也不要为了「看起来全绿」去扩范围。
3. 不要启本机隔离测试库。
4. 只开未合并单，不合入。

二、主线失败事实（以 #81 合入后主线这次运行为准，先核再修）

- 提交：f1e7c5c8bca4229e00e696d828ead2ab80d49520（#81 合入后的主线）
- 慢档工作流运行：https://github.com/supdger/sandadmin/actions/runs/46137841899
- 失败工作：
  - 慢档：PHPUnit 三库矩阵（postgres-15）https://github.com/supdger/sandadmin/actions/runs/46137841899/job/140957031217
  - 慢档：PHPUnit 三库矩阵（postgres-17）https://github.com/supdger/sandadmin/actions/runs/46137841899/job/140957031079
- 两个版本的 PHPUnit 摘要相同：Tests: 1208, Assertions: 8571, Errors: 24, Failures: 1, Incomplete: 101。PHPUnit 步骤退出码 2。
- 24 个错误集中在集成测试，表面原因是外键或检查约束不成立，例如：
  - DictServiceTest（9 个）：fk_sand_system_dict_type_created_by / updated_by、fk_sand_system_dict_item_created_by、fk_sand_system_audit_log_actor
  - LifecycleRepositoryTest（4 个）：ck_sand_system_lifecycle_request_batch、fk_sand_system_lifecycle_request_requested_by、ck_sand_system_lifecycle_request_stage_key 等
  - NotificationRepositoryTest（1 个）：ck_sand_system_announcement_published
  - PackageOpsTest（10 个）：同类外键或检查约束
- 1 个失败：Sandadmin\\Tests\\Integration\\Infra\\Monitor\\MetricSampleColumnsTest::testColumnsMatchServerStatusFields。期望列名是 collected_time、cpu_cores、cpu_usage_percent、disk_*_gb、memory_*_mb 等，实际库表仍是 cpu_percent、disk_*_bytes、mem_*_bytes、sample_time。先核对是迁移/表结构没跟上，还是断言写错，按当前已定口径把两边对齐，不要只改断言来「过门禁」而把真实结构问题留下，也不要扩大成无关重构。
- 同一运行里 mysql-8.4、e2e、dependency-audit 也是红的。mysql-8.4 与 e2e 是已登记的允许失败，不要改登记。dependency-audit 在 #125 合入前仍可能红，不在本单范围，不要为它改 composer 审计或把 #125 合进来。

开工前先自己把上述日志再核一遍，确认主线仍是该提交、失败形态没有被别人改掉。若主线已前进或失败形态已变，以当时主线慢档 PostgreSQL 15/17 的真实失败为准，并写入 RESULT。

三、做法与边界

- 从当前 origin/main 开新分支，例如 fix/slow-pg-15-17-fix-1128，不要叠在 #125、#127、#128、#129 或仍在跑的 hr1c-pubkey-kid-revoke-1128 分支上。
- 不要改仍在跑的 hr1c 作业目录，不要合入或改动这些未合并单：#114、#125、#126、#127、#128、#129。
- 不要用 known_failure / 允许失败 / 跳过用例的办法把 PostgreSQL 15/17 的失败藏掉。必要的修复（测试夹具补用户、迁移或列名对齐等）可以做，但必须是把检查真正修好，而不是把红灯登记掉。
- 不要改 mysql-8.4、e2e 已登记的允许失败，不要把 web 审计或 composer 审计扩进本单，不要动 composer.lock，不要为 dependency-audit 做例外。
- 不要启本机隔离测试库，不要发布、不要出生产包、不要部署、不要线上验证。
- 不要把「第一批检查全部通过」写成已成立。
- 不要打断正在跑的作业。

四、验证与开单

能在不启本机隔离测试库的前提下，把修法、根因和局部验证写清楚。优先依据主线这次 CI 日志定位，再用现有、已允许的本地手段验证你改到的那几处；不要为了跑全量慢档去新建或启动隔离测试库。开单后远端慢档会再跑 PostgreSQL 15/17，RESULT 里记下未合并单 URL，并写明远端检查尚未作为已通过事项声称。

本地证过且范围没有越界后，推送本任务分支，开未合并改动单、不合。推送前先查远端：若已有只修这件事的未合并单，不要重复开单，把现有单的完整 URL、state、分支、SHA 和验证结果写入 RESULT 后结束。

五、交付

RESULT.md 写清：基线 SHA、根因、改了什么、为什么这不是用 known_failure 藏红灯、有没有改 mysql-8.4 或 e2e 的允许失败登记（必须是没有）、有没有启本机隔离测试库（必须是没有）、未合并改动单的完整 URL，以及未合入、未把第一批检查写成全部通过。

最后一行输出：
=== RUN COMPLETE ===
