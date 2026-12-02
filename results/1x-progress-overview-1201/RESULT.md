框架核心已验收约 **36.7–65.5 人天**，按老板指定的 150–260 人天分母、下限对下限/上限对上限约 **24.5%–25.2%**；整个框架约 **13.5%–16.0%**；SandIAM 和 SandAI 乙类仍是 **0%**。

核查时间口径：本机 `gh` 可只读访问 `supdger/sandadmin`；main 尖仍是 `b012dad91fed413b9e0fa6bc0b95dbd636820704`，即 PR #140，2026-11-30 03:17 UTC 合入，之后没有新东西合进 main。本文只读核查；除本文件外没有改仓库、配置、进度文件，没有提交、推送、合并、建库或动服务。

## 一张短清单

| 部分 | 当前可计进度 | 分母 | 百分比 | 说明 |
|---|---:|---:|---:|---|
| 框架核心 | **36.7–65.5 人天** | **150–260 人天** | **约 24.5%–25.2%** | 已合并进 main、能对照 v4/核心拆分行、并有验收证据的部分 |
| 整个框架（含嵌在里面的插件归属行） | **38.2–68.5 人天** | **283–429 人天** | **约 13.5%–16.0%** | 框架核心 36.7–65.5，加 SandAI 甲类流式基础层已验收 1.5–3；不把 SandAI 甲类算进框架核心 |
| SandIAM | **0 人天** | **125–191 人天** | **0%** | 2026-11-19 后 `supdger/sand-iam` 没有查到 merged PR |
| SandAI 乙类 | **0 人天** | **39–77 人天** | **0%** | 2026-11-19 后 `supdger/sand-ai` 没有查到 merged PR；流式基础层是甲类，不进乙类完成率 |
| SandWorkflow | **0 人天** | 嵌在框架内约 28.9–37.5 人天，另有 install.sql 转 MySQL 0.8–2 与 SandLicense 未拆 | **0%** | 2026-11-19 后没有 merged PR；PR #9、#10 仍开着 |
| SandLicense | **0 人天** | 嵌在框架内约 8.05–11 人天，另有 install.sql 转 MySQL 0.8–2 与 SandWorkflow 未拆 | **0%** | 没查到 2026-11-19 后 merged PR |
| sand-core / sand-package | **0 个可计功能人天** | 不单列 | — | sand-core PR #29 已合并但只是合并前门禁；sand-package 没查到新增可计功能 |

## 我是怎么算出 36.7–65.5 的

老板给的 2026-11-19 基线是 **13.8–27.5 人天**。我把它当固定起点，没有重算基线本身。之后只加满足这三条的增量：已合进 main；有同范围验收证据；能在 v4 或核心拆分行里找到人天。找不到行级映射的，不写进分子。

| 增量 | 对应工作 | 计入 |
|---|---|---:|
| [PR #100](https://github.com/supdger/sandadmin/pull/100) MCP 业务工具、权限门、文件审计 | v4「框架即 MCP 服务」里尚未计入的工具集、权限审计、测试部分；机器令牌和高危确认另属其他行 | **3–5.5** |
| [PR #102](https://github.com/supdger/sandadmin/pull/102) KeyProvider 与 AES-256-GCM 字段加密 | 密钥管理接口 + 密钥加密无库部分；存量密文轮换未做 | **2–3.5** |
| [PR #103](https://github.com/supdger/sandadmin/pull/103) 安全文档、漏洞响应、插件签名密钥管理规范 | 这些行的交付物本身就是文档 | **1.3–2.5** |
| [PR #104](https://github.com/supdger/sandadmin/pull/104) 测试判定口径门禁 | 模块测试目录、改动行覆盖率、测试数据工厂、菜单页冒烟 | **1.5–3** |
| [PR #105](https://github.com/supdger/sandadmin/pull/105) 雪花发号器与两类主键约定 | 编号策略里的无库部分；外键检查和两库测试余量未计 | **0.3–0.7** |
| [PR #106](https://github.com/supdger/sandadmin/pull/106) artd 残留宿主页面迁移 | artd 残留页面搬迁 | **0.5–2** |
| [PR #107](https://github.com/supdger/sandadmin/pull/107) 安全响应头、Origin/CSRF、CORS | 安全响应头 + 安全基线收尾中的 Origin/跨域部分 | **1–1.8** |
| [PR #108](https://github.com/supdger/sandadmin/pull/108) AI 上下文打包 | 独立审计新增表里的 AI 上下文打包 | **0.3–0.5** |
| [PR #110](https://github.com/supdger/sandadmin/pull/110) AI 改代码闭环的无库部分 | 模块测试规范、保留上一版与回退命令；迁移回退验证未计 | **1.5–3** |
| [PR #111](https://github.com/supdger/sandadmin/pull/111)，再由 [PR #138](https://github.com/supdger/sandadmin/pull/138) / [PR #140](https://github.com/supdger/sandadmin/pull/140) 补强双库证据 | 统一迁移执行器、迁移目录与基线入仓；只按核心拆分 B4+B5 计，不把整个迁移机制改造行计满 | **3–3** |
| [PR #138](https://github.com/supdger/sandadmin/pull/138) MySQL 8.4 方言与迁移支持 | 「两种库通用写法底座」 | **4.5–4.5** |
| [PR #137](https://github.com/supdger/sandadmin/pull/137) 登录/公开端点共享限流 | 认证与会话加固里明确拆出的限流部分；会话收紧、越级保护未计 | **1–2** |
| [PR #117](https://github.com/supdger/sandadmin/pull/117) 统一出站 HTTP 与 SSRF 防护 | Webhook 安全三件里明确拆出的 SSRF 校验组件；端点密钥、熔断未计 | **0.5–1** |
| [PR #94](https://github.com/supdger/sandadmin/pull/94) / [PR #97](https://github.com/supdger/sandadmin/pull/97) 及后续真实库证据 | PackageOps 七个子项里已完成且有证据的五项：离线/CLI 安装执行 1–2、zip+sha256 0.2–0.5、生命周期状态机入库 0.5–1、依赖闸 0.3–0.5、系统更新探测 0.5–1 | **2.5–5.0** |

算式：

```text
13.8–27.5（11-19 基线）
+ 11.4–22.5（#100/#102/#103/#104/#105/#106/#107/#108/#110）
+ 3–3（迁移执行器与基线入仓）
+ 4.5–4.5（双库写法底座）
+ 1–2（限流）
+ 0.5–1（SSRF 校验组件）
+ 2.5–5.0（PackageOps 已完成五个子项）
= 36.7–65.5 人天
```

PackageOps 我**没有**把整行 5.7–11.5 全算进去：真实签名子项 2.7–5.0 还缺正式签名工具/密钥保管闭环的清晰完成证据，失败恢复子项 0.5–1.5 也缺同范围真实验收证据；所以这两块仍放在「待核算」。[PR #127](https://github.com/supdger/sandadmin/pull/127) / [PR #131](https://github.com/supdger/sandadmin/pull/131) 已做公钥内嵌、kid、离线吊销、白名单审计，但 v4 没有把真实签名子项再拆成可折人天的小行，不能编一个数。

## 主要验收证据在哪

- 11-19 基线：`~/agent-work/assistant/progress-1119/RESULT.md`。
- #100/#102/#106/#108：实现与审计链在 `1a-mcp-tools-1119`、`4e-audit-pr100-1119`、`4d-audit-pr102-1119`、`6a-audit-pr106-1119`、`6b-audit-pr108-1119`、`7a-merge-audited-2-1119`。
- #103：`8b-audit-pr103-1119`、`9b-merge-pr103-1119`。
- #104：`9h-audit-merge-pr104-1119`、`10a-merge-pr104-1119`。
- #105：`8a`/`10d` 审计记录与 10j 合并记录。
- #107：`8c-audit-pr107-1119`、`10e-audit-merge-pr107-1119`。
- #110：`10j-fix-audit-merge-pr110-1119`。
- #111：`9i-audit-merge-pr111-1119`；实现记录显示临时 PostgreSQL 上跑过升级、回退、再升级。
- #138：`~/agent-work/assistant/mysql-dialect-1129/RESULT.md`；里面有双库集成测试、MySQL 迁移、插件装/升/卸真实 MySQL 验证。PR #140 的正式验收文件 `~/agent-work/assistant/hr3-db-mysql-ci-1129/技术总监验收-140.md` 又确认 MySQL 8.4 集成 CI 已按同一套迁移和 integration 测试跑通。
- #137：`~/agent-work/assistant/rate-limit-2-3-1129/RESULT.md`，进度记录写明技术总监验收后合入。
- #117：`~/agent-work/assistant/12e-outbound-http-1119/RESULT.md`，有未参与实现的独立验收；之后由技术总监合入。
- PackageOps：`~/agent-work/grokbot/pkgops-accept-1118/RESULT.md`、`pkgops-probe-1118/RESULT.md`、`~/agent-work/assistant/3m-reaudit-packageops-1119/RESULT.md`；真实 MySQL 装/升/卸证据在 `mysql-dialect-1129/RESULT.md`。

## 做了但还不能算的活

这些活不等于没做，只是按老板口径现在不能进分子。

| 工作 | 当前状态 | 为什么还不能算 / 如果以后验收大约能加多少 |
|---|---|---|
| https://github.com/supdger/sandadmin/pull/79 | 仍开着，base main | 监控和工具批次，和多条 v4 行有重叠，但没有可逐行折算的验收映射；待核算 |
| https://github.com/supdger/sandadmin/pull/95 | 仍开着，base main | 真实启动冒烟门禁；没有找到 v4 同范围独立人天行；待核算 |
| https://github.com/supdger/sandadmin/pull/96 | 仍开着，base main | 组织上下文三接口对应多组织三接口/租户作用域行，但总行分别是 2–4 和 1.5–3，本 PR 只是其中一部分，缺准确切片；待核算 |
| https://github.com/supdger/sandadmin/pull/121 | 仍开着，base main | 输出脱敏可能对应安全基线收尾剩余 0.7–1 的一部分，但 SQL 拼接检查是另一部分，切不开；待核算 |
| https://github.com/supdger/sandadmin/pull/141 | 仍开着，base main | 第一批 8 页 mock 演示切片。产品体验复验已说“本岗可以通过”，但它还没合进 main；宿主前端重做在 57–60 人天基数里没有页级人天表，不能估 |
| https://github.com/supdger/sandadmin/pull/146 | 已合并，但只合进 `feat/fe-batch1a-1129` | 不是 main；完整度改版产品复验通过也不能计。合进 main 后仍缺页级人天映射，待核算 |
| [PR #142](https://github.com/supdger/sandadmin/pull/142)、[PR #143](https://github.com/supdger/sandadmin/pull/143)、[PR #144](https://github.com/supdger/sandadmin/pull/144)、[PR #145](https://github.com/supdger/sandadmin/pull/145) | 仍开着，base 都是 `feat/fe-batch1a-1129` | 第一批后续切片，不在 main；页级人天待核算 |
| [PR #147](https://github.com/supdger/sandadmin/pull/147) | 仍开着，base `feat/fe-batch1a-1129` | 三项体验遗留修过一次又被独立审校 REJECT，返工/基线处理未完；不在 main |
| [PR #148](https://github.com/supdger/sandadmin/pull/148) | 仍开着，base `feat/fe-batch1a-1129` | 施工单目录发布剔除的小基础设施单，不在 main；且更像已计 T-5 的修补，不应重复计 |
| sand-workflow [PR #9](https://github.com/supdger/sand-workflow/pull/9)、[PR #10](https://github.com/supdger/sand-workflow/pull/10) | 仍开着 | workflow 后端/前端总行有数，但这两个 PR 只是局部且未合并；待核算 |
| [PR #101](https://github.com/supdger/sandadmin/pull/101) 插件命名连接四规则 | 已合进 main | 确实做了，但同一行还包含运行期账本、outbox、审计异步等语义，缺官方切片人天；不能把剩余整行算进去，待核算 |
| [PR #113](https://github.com/supdger/sandadmin/pull/113) 路由权限静态门禁、[PR #114](https://github.com/supdger/sandadmin/pull/114) 常驻内存安全、[PR #115](https://github.com/supdger/sandadmin/pull/115) 输入加固、[PR #116](https://github.com/supdger/sandadmin/pull/116) 拒收插件迁移、[PR #118](https://github.com/supdger/sandadmin/pull/118) 可观测基础、[PR #128](https://github.com/supdger/sandadmin/pull/128) SafeFs、[PR #132](https://github.com/supdger/sandadmin/pull/132) systemd 自愈、[PR #133](https://github.com/supdger/sandadmin/pull/133) 优雅排空、[PR #139](https://github.com/supdger/sandadmin/pull/139) 连接复用/ready 探针 | 都已合进 main | 多数来自后来安全/稳定性补强清单，不在老板指定的 v4 f1 或 11-17 独立审计新增表里；有些可能只对应大行的一部分，但没有行级人天映射，全部先写待核算 |
| [PR #124](https://github.com/supdger/sandadmin/pull/124) 运行规范文档、[PR #126](https://github.com/supdger/sandadmin/pull/126) 威胁模型文档 | 都已合进 main | 是有价值的文档，但 v4 指定口径里查不到同范围人天行；不能按文档页数或 PR 大小估 |
| [PR #122](https://github.com/supdger/sandadmin/pull/122) 日志留存修正 | 已合进 main | 这是修正 PR #89 已计部分的问题；基线已经给 PR #89 文件日志部分计过 0.3–0.5，不能再加一遍 |
| [PR #81](https://github.com/supdger/sandadmin/pull/81) / [PR #136](https://github.com/supdger/sandadmin/pull/136) / [PR #140](https://github.com/supdger/sandadmin/pull/140) 合并门禁和双库 CI | 已合进 main | 对工程很有用，也增强了 PR #111/#138 的证据；但 B1、门禁自保护、快慢两级等行都只部分完成且拆不开人天，暂不计 |
| [PR #127](https://github.com/supdger/sandadmin/pull/127) / [PR #131](https://github.com/supdger/sandadmin/pull/131) 插件信任根、kid、吊销 | 已合进 main | 属于真实签名子项的重要部分，但 v4 的真实签名 2.7–5.0 没再细分；正式签名工具、密钥保管闭环证据不足，待核算 |
| PackageOps 剩余两项 | 部分已做 | 若真实签名和失败恢复以后补完同范围验收，理论上最多还对应 **3.2–6.5 人天**（2.7–5.0 + 0.5–1.5）；现在不能加 |
| 正在跑的 goal/queue 小项 | 未合 main | 包括一般 1、2、4 体验项和施工单剔除基础设施；不合 main 不计，且大多没有单独人天映射 |

## grokbot 报的数差在哪

我原样核到的 grokbot 最新口径是：

- `~/agent-work/grokbot/progress-recalc-1128/recalc-1129-1920.md` 写：分子 **37.2–64.5 人天**，分母 **183.5–320 人天**。
- 同一文件写：最宽区间 `37.2/320 ≈ 11.6%`，`64.5/183.5 ≈ 35.1%`；但配对口径是 `37.2/183.5 ≈ 20.3%`、`64.5/320 ≈ 20.2%`。
- `~/agent-work/grokbot/account-handoff/account-handoff/进度.md` 之后反复写「完成率仍约 **11.6%–35.1%**」，一直沿用到 2026-12-01 21:57 附近。

差别逐条说：

1. **分母不同。** grokbot 用 183.5–320，算法是「1b 剩余核心 150–260 + 1.0 净新增 33.5–60」。老板这次指定用 **150–260** 当框架核心分母，所以我按 150–260 算。另有一个原文层面的张力要如实写：1b/10g 文件里，150–260 其实被称作“框架核心剩余”，不是严格总盘；但老板 2026-11-19 已把 13.8–27.5 / 150–260 说成约 9%–11%，本任务又明确要求照这个口径，所以这里按老板口径执行。
2. **百分比配法不对。** 老板要求下限对下限、上限对上限。grokbot 对外用的 11.6%–35.1%，是把低分子配高分母、高分子配低分母交叉出来的最宽区间。按它自己的分子分母配对，其实约 **20.2%–20.3%**，不是 11.6%–35.1% 这么宽。
3. **它把一些 v4 里没有同范围人天映射的后来补项算进了分子。** 例如威胁模型文档、运行规范文档、常驻内存安全、输入加固、systemd、自愈/排空、连接复用等。这些活很多确实合并了，但在老板指定的 v4 f1 和 11-17 独立审计新增表里查不到可直接折算的行，我全部先放“待核算”。
4. **它又漏掉了一些 v4 里本来能计的活。** 例如统一迁移执行器和基线入仓，我按核心拆分 B4+B5 计 3 人天；PackageOps 我没有全计，但按七个子项中已有证据的五项计 2.5–5.0。grokbot 这两项都按 0 处理，偏保守。
5. **同一成果口径不同。** #122 日志留存修正，grokbot 加了 0.3–0.5；但老板基线里 #89 的文件日志部分已经计过 0.3–0.5，所以这只是把已计部分修正确，不应再加。
6. **部分行的人天来源不同。** 例如限流，grokbot 按后续补强清单计 0.5–1.5；v4 的安全行明确把限流部分写成 1–2，我按 v4 计。统一出站 HTTP，grokbot 按后续清单计 1–2；v4 里能明确对应的只有 SSRF 校验组件 0.5–1，我只按 0.5–1 计。
7. **总巧合：** grokbot 的分子 37.2–64.5 如果放进老板指定的 150–260 分母并配对，百分比也约 24.8%。这和我重算的 24.5%–25.2%很接近；但两边分子组成并不一样，不能说明它逐项都对。真正误导老板的是对外报了一个交叉配出来的超宽区间。

## 查到的事实

- `supdger/sandadmin` main 尖：`b012dad91fed413b9e0fa6bc0b95dbd636820704`，PR #140，2026-11-30 03:17 UTC。
- 2026-11-19 后合进 main 的主要 PR 包括 #81、#94/#97、#98、#100–#111、#113–#118、#120、#122–#140。
- #146 的 base 是 `feat/fe-batch1a-1129`，不是 main；#141 仍 open，base 才是 main。
- #142–#145、#147、#148 都仍 open，base 是 `feat/fe-batch1a-1129`。
- `supdger/sand-ai`、`supdger/sand-iam` 2026-11-19 后没查到 merged PR。
- `supdger/sand-workflow` 2026-11-19 后没查到 merged PR；#9、#10 仍 open。
- `supdger/sand-core` 只有 #29 merged，是 CI 门禁；`supdger/sand-license`、`supdger/sand-package` 没查到 2026-11-19 后 merged PR。
- 第一批 8 页体验复验文件 `体验验收结论-完整度改版复验-1201.md` 的结论是“本岗体验复验可以通过”，但同一文件明确写“现在仍不合、不发布、不交老板，这不是交付通过”。

## 查不到或不能确认的

- 没有找到一份单独命名为“技术总监验收 #138”的验收文件；能用的是 #138 实现证据、进度记录中“总监独立验收并合入”的记载，以及 #140 正式验收文件对 MySQL 集成链的确认。
- 找不到宿主前端重做的页级人天表，所以第一批 8 页即使以后合进 main，也只能写待核算，不能编一个页数百分比。
- 找不到 SafeFs、路由权限静态门禁、常驻内存安全、优雅排空、连接复用、威胁模型、运行规范在 v4 f1 或 11-17 独立审计新增表里的同范围人天行。
- 找不到 SandIAM、SandAI 乙类在 2026-11-19 后已合并且验收的实现证据。
- 找不到 #147 已通过的最终独立验收；已查到的是一次 REJECT 和后续返工/基线处理安排。
- 没有把 24.5%–25.2% 当成精确工程测量；它是按现有行级估算和验收证据折算的粗进度。真正的 uncertainty 主要来自人天区间本身，以及若干已合并但无行级映射的工作没有计入。

=== RUN COMPLETE ===
