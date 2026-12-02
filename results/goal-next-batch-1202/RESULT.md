# RESULT — goal-next-batch-1202

大白话：本批目标按最终方案达成。三家方案流程走完后，本批只承诺两项：C6 根 `AGENTS.md` 纠偏、C7 单机文件存储启动守卫；两项都已实施、核验并合并进 `main`。PR 分别是 #151 和 #154，两个 PR 的 16 项托管检查（含 dependency-audit）全绿，Neon 独立核验均为 PASS。C1/C2/C3/C4/C5 没做，原因分别是超 4 小时、与在途 PR 冲突、事实前置不足或本批时间不够。没有建库、没有迁移、没有改编号表，也没有输出秘密。

## 交付清单

| 项 | 状态 | PR | 合并提交 | 结论 |
|---|---|---|---|---|
| C6 根 AGENTS.md 按真实结构改写 | 已合并 | https://github.com/supdger/sandadmin/pull/151 | `1e95e94eb7c2761a036e634cddc2ed0ca442f587` | Neon PASS，16/16 checks SUCCESS |
| C7 单机文件存储启动守卫 | 已合并 | https://github.com/supdger/sandadmin/pull/154 | `9f5ab4649873e278e7e8797391a21af8489e430d` | Neon PASS，16/16 checks SUCCESS |

收口时 `origin/main`：`9f5ab4649873e278e7e8797391a21af8489e430d`，即 #154 合并提交。

## 三家方案流程

- 独立稿：Fable、Astra、Carbon 三家均已产出。Carbon 前两次复杂提示超时无输出，第三次用未污染的独立浓缩输入成功；一次误开的带倾向提示 fast 进程被立即终止，输出未使用。
- 互审：Fable 审 Carbon，Carbon 审 Fable，材料在 `plans/` 与 `agy/`。
- 最终方案：Astra 对照自己稿、两家原稿和两份互审后写 `plans/final-plan-1202.md`。
- 最终取舍：只做 C6 → C7；C7 不采用 flock、目录探针或生产单机确认开关。生产未声明实例数告警放行，显式多实例生产拒启，非法值任何环境拒启。

## C6 — 根 AGENTS.md 纠偏

### 改动

只改 `AGENTS.md`：纠正 1.x 内核在 `server/src`、`web/` 是 React 19 + Semi Design、`sandadmin-artd/` 是退役中的 0.x Vue 工程、PHP 下限 8.4、数据库下限 PostgreSQL 15+ / MySQL 8.4 LTS+，并补齐真实 CI 与 `tools/pre-merge.sh` 入口。删除了“无 CI”“核心业务后端不在本仓”等过时表述和个人绝对路径。

### 验证与三关

- diff 范围：1 个文件，11 insertions / 10 deletions。
- 事实核对：`server/composer.json` PHP `>=8.4`；`web/package.json` pnpm/typecheck/lint/test；backend database reference 含 MySQL 8.4 LTS；workflow 文件存在。
- `python3 tools/naming_check.py notes AGENTS.md`：rc 0。
- 本地 `pre-merge --fast` 曾因本机 `CurlOutboundClientTest` 固定端口段被 `[::1]:19100` 的 node 监听干扰而失败；该失败与文档 diff 无关。GitHub 干净环境中的 `phpunit` 与快档均绿，Neon 复核后接受该证据。
- Neon 第一轮 REJECT 指出 Node 版本来源表述不准，已修；第二轮 PASS：`agy/neon-c6-recheck.md`。
- 页面真点/截图/逐页体验：不适用。此项无页面、无前端改动；最终方案明确无需截图。`shots/` 因此为空。

## C7 — 单机文件存储启动守卫

### 改动

PR diff 严格限定 7 个文件，+632 行：

- `server/config/file.php`：新增 `file.instances`，直接读取 `SANDADMIN_INSTANCES` 原值，区分未设置与显式非法值。
- `server/.env.example`：新增单机部署说明和 `SANDADMIN_INSTANCES = 1` 示例。
- `server/src/Application/File/StorageTopology.php`：纯解析与启动策略，严格接受正整数或无损十进制数字串。
- `server/app/bootstrap/FileStorageGuard.php`：接入现有启动守卫链；拒启先写 STDERR、再请求停主进程、再抛错；告警只由 `webman` 组 0 号 worker 写。
- `server/config/bootstrap.php`：登记一次新守卫。
- 两个新单测文件：覆盖完整行为表、严格解析、进程组告警、拒启顺序和 CLI 子进程边界。

行为表：

| `SANDADMIN_INSTANCES` | 生产 | 非生产 |
|---|---|---|
| 未声明 | 告警并放行 | 放行 |
| 显式 `1` | 放行 | 放行 |
| 合法值 >1 | 拒启 | 告警并放行 |
| 空串、0、负数、非数字、溢出等非法值 | 拒启 | 拒启 |

### 验证与三关

- 定向 PHPUnit：`StorageTopologyTest|FileStorageGuardTest|StorageConfigTest`，83 tests / 421 assertions，通过。
- 相邻守卫回归：20 tests / 27 assertions，通过。
- PHPStan：全量无错误；新守卫和配置文件单独补跑也无错误。
- TypePHP diff scan：FAIL=0；返工把告警注入从变量 callable 改成 PSR `LoggerInterface`，消除变量函数调用。
- `tools/pre-merge.sh --fast`：全部门禁通过，rc 0；PHPUnit unit 1266 tests / 8947 assertions。
- `naming_check`：7 个文件无 FAIL/WARN。
- CLI 子进程真跑：允许情形退出 0，拒启情形非 0，STDERR 顺序为诊断、halt、抛错；未监听端口、未发真实停机信号。该项是本后端改动的“真点”证据。
- Neon 独立核验 PASS：`agy/neon-c7-review.md`。
- 页面真点/截图/逐页体验：不适用。此项无页面、无前端改动；最终方案明确无需截图。

## 性能、常驻内存与对标

- C7 对标 go-zero/Spring Boot 的启动期配置校验：启动时纯判定，失败 fast-fail。
- 每请求新增拓扑检查 0、数据库/网络调用 0、新增 Timer 0、新增队列 0、新增常驻可变句柄 0。
- 无业务性能目标，因此未做压测；这是结构约束，不伪报 QPS 数字。
- 不使用 flock 的原因：跨机本地盘互相不可见，文件锁防不住真正风险；不同 Workerman 进程组都有 0 号 worker，反而可能自锁。

## 没做的项和原因

| 项 | 状态 | 原因 |
|---|---|---|
| C1 表格导入基座与导出公式注入规约 | 未做 | 1.2–2 人天，含契约、后端、前端弹窗和真点；与 #79 用户导出路径重叠，超本批 4 小时。 |
| C2 中间件链生产守卫 | 未做 | 宿主现有鉴权事实和插件运行链分类未清，不能用统一规则直接拒启；与 #79 中间件改动重叠。 |
| C3 审计/日志/搜索写入接口 | 未做 | #79 正形成日志/搜索实现；强审计回执、缓冲丢损上限和接口形状需要更长设计，不能抢在途工作。 |
| C4 门禁机器可读报告 | 未做 | eligible 但顺延；改受保护 `tools/` 与 workflow，和 #95 同路径，本批时间不够。 |
| C5 SQL 拼接静态检查 | 未做 | eligible 但顺延；需要先区分值拼入、白名单标识符、方言片段和绑定负例，且同受保护路径/#95 有冲突风险。 |
| #147/#148/#149/#150、Astra 吸收、#79/#95/#96/#121 | 未接管 | 按任务硬边界排除或在途，不重复、不代合。 |

## dependency-audit / #150

#150 仍不是本批任务，也没有代合。#151 与 #154 各自当前候选提交上的 dependency-audit 都是 SUCCESS，因此没有触发“等待 #150”的合并阻塞。两个 PR 的非 SUCCESS 检查数均为 0。

## 边界确认

- 未建库、未启动临时库/容器、未跑迁移、未改编号表。
- 未 force push、未改别人分支历史、未使用 `--no-verify`。
- 未改仓库设置、分支保护、workflow 或锁文件。
- 未写密码、token、Key；未把秘密写入仓库或结果。
- 未使用 Cursor、云端会话或额外子代理。子代理只用了本目录允许的 `planner-fable`、`astra`、`core-coder`；Carbon/Neon 均通过本机 `agy` CLI。
- 前端 Semi MCP 未调用：本批两项均无前端改动，RESULT 中如实记录调用次数为 0。

## 证据位置

- 最终方案：`plans/final-plan-1202.md`
- C6 Neon PASS：`agy/neon-c6-recheck.md`
- C7 Neon PASS：`agy/neon-c7-review.md`
- C7 pre-merge 全绿日志：`c7-premerge-rework.log`
- C7 定向测试日志：`c7-local-tests.log`
- C6/C7 diff 与检查证据：`c6-*`、`c7-*` 文件
- 截图目录：`shots/`（本批无页面改动，按最终方案无截图）

=== RUN COMPLETE ===
