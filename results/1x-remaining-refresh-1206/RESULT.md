# RESULT：1.x 框架核心剩余工作清单刷新（2026-12-06）

一 无库非核心：11 项（未完 7）；可核算剩余 3–3.5 人天，另 2 项待核算。
二 数据库底座：20 项（未完 17）；可核算剩余 18.6–28 人天，另 5 项待核算。
三 鉴权与用户权限：20 项（未完 20）；可核算剩余 27.3–43.4 人天，另 4 项待核算。
四 业务基础能力与页面：22 项（未完 19）；可核算剩余 21–38.5 人天，另 6 项待核算；feat 分支页面证据单列不计项。
五 上线前关口：24 项（未完 17）；可核算剩余 7.8–16.8 人天，另 7 项待核算。

## 口径与证据边界

- 免费模型核对：`~/agent-work/assistant/models.txt` 中 `swe-2-1-high` 标为 Free；本轮未派子代理、未开会话、未改仓库、未开 PR。
- 核查基线：`supdger/sandadmin` main 尖为 `3b7303aa3c734207dba502cd79e356b5c676122e`（merge [PR #157](https://github.com/supdger/sandadmin/pull/157)）；`feat/fe-batch1a-1129` 尖为 `06248224051322cbf99a668e1b8b2d4492aed126`（merge [PR #149](https://github.com/supdger/sandadmin/pull/149)）。
- 使用 `gh pr list --state merged` 核查 2026-11-19 后 merged PR；对关键 PR 用 `gh pr view` 读标题、正文与文件清单。11-19 前已合入、且原拆分已作为既有状态记录的 PR（如 #82、#83、#86、#89、#91）只作基线证据保留。[PR #97](https://github.com/supdger/sandadmin/pull/97) 的直接 base 是 `feat/kernel-api-runtime-align`，这里只作为 [PR #94](https://github.com/supdger/sandadmin/pull/94) 叠支进入 main 的证据链引用。
- 状态口径：`已完成` 只表示该清单行在 main 中已有同范围交付证据；`部分完成` 写明剩余；`未开始` 不否认有外围工作，只表示未查到同范围完成证据。
- 人天口径：未完成且无切片的行按原人天区间计入“可核算剩余”；部分完成但无官方切片的行写 `待核算`，不扣减、不编数；每组已知合计按下限加下限、上限加上限。
- 2.0 无库任务表是第 1 节若干父行的执行切片；为避免重复计数，五组项数与人天只按第 1 节 97 条原始清单统计，2.0 表只更新状态。
- “核心功能”原表没有独立列；本刷新按是否直接提供运行期、安全或业务能力补标：工程文档、门禁、流程治理为“否”。
- 原始行之间本身有重叠或父子关系，本表不额外去重；各组合计只是行级算术口径，不是项目总剩余。
- 不算完成百分比；不写密码、token、Key。

## 五组归类明细（第 1 节原始 97 行）

### 一 无库非核心（免费模型可做）

项数 11；已完成 4；可核算剩余 3–3.5 人天；待核算 2 项（N-e、N-w）。

| # | 项 | 原人天 | 需建库 | DDL/迁移 | 核心功能 | 未拍板 | 状态与 PR 证据 | 剩余什么 | 剩余人天 |
|---|---|---:|---|---|---|---|---|---|---:|
| B17 | 不支持清单与部署文档 | 0.5 | 否 | 否 | 否 | **MySQL 版本**（原文写「8.0 以上」，总表五-1 待确认） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5 |
| N-e | AGENTS.md 和文档改写（D 节必改 6，v4:421–430） | 0.5 | **否** | 否 | 否 | 不写 MySQL 版本细化 | 部分完成：[PR #98](https://github.com/supdger/sandadmin/pull/98) 覆盖 map，[PR #151](https://github.com/supdger/sandadmin/pull/151) 按真实结构纠正根 AGENTS.md | D 节必改 6 中插件契约指路、artd 发布配置/zip 拷贝约定退役标注等文档项未逐项闭合 | 待核算 |
| N-f | N1 SECURITY.md | 0.5–1 | **否** | 否 | 否 | 否 | 已完成（仓库内文档口径）：[PR #103](https://github.com/supdger/sandadmin/pull/103) | 无；GitHub Private Vulnerability Reporting 属仓库设置，不计入本次代码剩余 | 0–0 |
| N-g | N3 安全响应头 | 0.5–1 | **否** | 否 | 否 | Referrer-Policy 单值待总监定（技术选型，不是老板事项） | 已完成：[PR #107](https://github.com/supdger/sandadmin/pull/107) | 无 | 0–0 |
| N-j | N6 CLA/DCO、贡献指南、CHANGELOG | 1–1.5 | 否 | 否 | 否 | **外部决定**（CLA 还是 DCO 要法务或老板定，v4:916） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–1.5 |
| N-k | N7 导出公式注入规约 | 0.5 | **否** | 否 | 否 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5 |
| N-n | N13 个人信息合规文档 | 0.5 | 否 | 否 | 否 | **外部决定**（法务口径，v4:1184） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5 |
| N-o | N16 支持周期与弃用政策文档 | 0.5 | 否 | 否 | 否 | **MySQL 版本**（支持矩阵） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5 |
| N-w | T-9 国际化留口 | 1.5–3 | 否 | 否 | 否 | **国际化**（总表五-4） | 部分完成：[PR #82](https://github.com/supdger/sandadmin/pull/82) 插件 i18n 收集点 | 错误码、文案 key、硬编码检查；国际化本身仍未拍板 | 待核算 |
| A11 | 门禁工具与规矩书进仓 | 0.5–1 | 否 | 否 | 否 | 否 | 已完成：[PR #83](https://github.com/supdger/sandadmin/pull/83)；[PR #152](https://github.com/supdger/sandadmin/pull/152) 验证 skill-sync 与盲测流程仍在 | 无 | 0–0 |
| A23 | AI 上下文打包 | 0.3–0.5 | **否** | 否 | 否 | 否 | 已完成：[PR #108](https://github.com/supdger/sandadmin/pull/108) | 无 | 0–0 |

### 二 数据库底座

项数 20；已完成 3；可核算剩余 18.6–28 人天；待核算 5 项（B2、B19、B20、N-c、AC-4）。

| # | 项 | 原人天 | 需建库 | DDL/迁移 | 核心功能 | 未拍板 | 状态与 PR 证据 | 剩余什么 | 剩余人天 |
|---|---|---:|---|---|---|---|---|---|---:|
| B2 | 统一连接入口 | 2.5 | 是 | 否 | 是 | 否 | 部分完成：[PR #139](https://github.com/supdger/sandadmin/pull/139) 做进程内连接复用、断线懒重建、残留事务断言与 ready 探针 | 命名连接注册表全量收口、慢查询/SQL 日志请求号、三个临时连接类删除、一万次请求泄漏与数据库重启恢复验证 | 待核算 |
| B3 | 主从读写分离 | 6 | 是（PG 和 MySQL 各一主一从） | 是（心跳表） | 是 | MySQL 版本 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 6 |
| B4 | 迁移执行器统一 | 1.5 | 是 | 是（账本表） | 是 | 否 | 已完成：[PR #111](https://github.com/supdger/sandadmin/pull/111)；双库证据 [PR #138](https://github.com/supdger/sandadmin/pull/138)、[PR #140](https://github.com/supdger/sandadmin/pull/140) | 无 | 0–0 |
| B5 | 迁移目录与基线入仓 | 1.5 | 是 | 是 | 是 | MySQL 版本（基线 MySQL 版） | 已完成：[PR #111](https://github.com/supdger/sandadmin/pull/111)；MySQL 对等迁移与 CI 证据 [PR #138](https://github.com/supdger/sandadmin/pull/138)、[PR #140](https://github.com/supdger/sandadmin/pull/140) | 无 | 0–0 |
| B10 | 缓存与锁 | 2 | 是（Redis、DB 兜底表、咨询锁） | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2 |
| B18 | 两种库通用写法底座 | 4.5 | 是 | 是 | 是 | MySQL 版本 | 已完成：[PR #138](https://github.com/supdger/sandadmin/pull/138)；MySQL CI [PR #140](https://github.com/supdger/sandadmin/pull/140) | 无 | 0–0 |
| B19 | 全局唯一主键 | 3 | 节点租约要库 | 是 | 是 | 否 | 部分完成：[PR #105](https://github.com/supdger/sandadmin/pull/105) 雪花发号器、两类主键约定与启动自检 | 节点租约表、租约续期/停发、基线主键改造、JSON 字符串化门禁、插件取号服务、并发/回拨/重启测试 | 待核算 |
| B20 | 老代码补齐（MySQL） | 5 | 是 | 是 | 是 | MySQL 版本 | 部分完成：[PR #138](https://github.com/supdger/sandadmin/pull/138) 双库方言/迁移/集成测试、[PR #140](https://github.com/supdger/sandadmin/pull/140) MySQL CI | 旧代码逐处改写、插入语句全面接 IdGenerator、sand-iam README、所有集成测试 MySQL 通过的同范围证据 | 待核算 |
| B21 | sand-core 双库 | 4–7 | 是 | 是 | 是 | MySQL 版本 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 4–7 |
| N-c | 迁移机制改造 | 5–8 | 是 | 是 | 是 | MySQL 版本（双方言） | 部分完成：[PR #111](https://github.com/supdger/sandadmin/pull/111) 第一批执行器/账本/基线，[PR #138](https://github.com/supdger/sandadmin/pull/138) MySQL 对等迁移，[PR #140](https://github.com/supdger/sandadmin/pull/140) CI | 插件迁移收集与命名空间记账、恢复点分档、卸载三选全矩阵等未逐项闭合 | 待核算 |
| N-l | N11 滚动升级迁移规则 | 0.5–1 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| N-m | N12 连接 TLS | 0.5–1 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| N-x | 雪花节点登记表 | 0.5–1 | 是 | 是（`sand_system_id_node`） | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| AC-4 | 编号策略落地 | 0.5–1 | 部分 | 否（发号器） | 是 | 否 | 部分完成：[PR #105](https://github.com/supdger/sandadmin/pull/105) 发号器与两类主键约定 | 外键同型检查、两库测试 | 待核算 |
| AC-5 | 连接代理与事务池出路 | 1–2 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| AC-9 | 读写分离覆盖插件 | 1.5–3 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5–3 |
| AC-10 | 大表在线变更 | 1.5–3 | 是 | 否 | 是 | **MySQL 版本**（INSTANT/INPLACE 依赖版本） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5–3 |
| A17 | 乐观锁约定 | 0.5–1 | 是 | 是（version 列） | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| A18 | 游标分页 | 0.3–0.5 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.3–0.5 |
| A21 | 存量迁移压基线 | 0.3–0.5 | 是 | 是 | 是 | 否 | 未开始；[PR #111](https://github.com/supdger/sandadmin/pull/111) 是基线入仓，不等同存量迁移压平基线的同范围验收 | 全部 | 0.3–0.5 |

### 三 鉴权与用户权限

项数 20；已完成 0；可核算剩余 27.3–43.4 人天；待核算 4 项（N-ab、AC-1、A2、A7）。

| # | 项 | 原人天 | 需建库 | DDL/迁移 | 核心功能 | 未拍板 | 状态与 PR 证据 | 剩余什么 | 剩余人天 |
|---|---|---:|---|---|---|---|---|---|---:|
| N-a | sand-core 旧面迁入宿主 | 1–2 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| B6 | 会话核心（鉴权 WP1） | 2 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2 |
| B7 | 登录闭环（WP3） | 1.5 | 是 | 是 | 是 | 否 | 未开始；[PR #137](https://github.com/supdger/sandadmin/pull/137) 只是外围共享限流，不等于登录闭环 | 全部 | 1.5 |
| B8 | 改密与会话管理（WP4/WP9） | 1.5 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5 |
| B9 | 数据权限 | 2 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2 |
| N-h | N4 高危操作 sudo | 2–3 | 是 | 是（`sudo_until_time`） | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2–3 |
| N-v | T-6 密码定期更换 | 0.5–1 | 是 | 是（字段） | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| N-ab | 锁屏 | 0.5–1 | 是 | 是 | 是 | 否 | 部分完成：前端 ScreenLock [PR #86](https://github.com/supdger/sandadmin/pull/86) | 与会话/sudo 联动，依赖 N4 | 待核算 |
| AC-1 | 多组织三接口与静态检查 | 2–4 | 是 | 否 | 是 | 否 | 部分完成：[PR #96](https://github.com/supdger/sandadmin/pull/96) 落地三接口与单租户默认实现 | 中间件接线、设施贯穿、跨组织裸 SQL 静态检查、需库集成测试 | 待核算 |
| AC-3 | 宿主账号层 | 1.8–3.4 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.8–3.4 |
| AC-6 | 会话 Redis 改造 | 2–3 | 是（Redis） | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2–3 |
| AC-8 | 权限版本号单调化 | 1–2 | 是（Redis、outbox 表） | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| S-1 | 双因素和恢复码 | 3–5 | 是 | 是 | 是 | **双因素范围**（总表五-2） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3–5 |
| S-2 | 找回密码全套 | 3–6 | 是 | 是 | 是 | 双因素联动 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3–6 |
| S-3 | 认证与会话加固 | 2–4 | 是 | 是 | 是 | 否 | 部分完成：[PR #137](https://github.com/supdger/sandadmin/pull/137) 完成登录/公开端点共享限流部分 | 会话 12h+30min 收紧、授权不越级（roleProtect 等效） | 1–2 |
| S-5 | 授权判定读主库 | 0.5–1 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| S-11 | 组织上下文安全 | 1.5–3 | 是 | 否 | 是 | 否 | 未开始；前置 [PR #96](https://github.com/supdger/sandadmin/pull/96) 已合，行内 fail-closed/前缀/越权矩阵未做 | 全部 | 1.5–3 |
| A1 | 机器令牌 | 3–5 | 是 | 是 | 是 | 否（R-1 已定） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3–5 |
| A2 | MCP 写操作三档、待确认请求 | 3–5 | 是 | 是 | 是 | 否 | 部分完成：[PR #100](https://github.com/supdger/sandadmin/pull/100) 有 x-mcp 三档口径和普通写 dry_run/幂等键入口；[PR #155](https://github.com/supdger/sandadmin/pull/155) 延长幂等回执 | 持久待确认请求表与状态机、人工 sudo 批准页/接口、批准后执行与审计闭环、持久幂等同 MCP 全链路 | 待核算 |
| A7 | 租户作用域机制 | 1.5–3 | 是 | 否 | 是 | 否（R-7 已定） | 部分完成：[PR #96](https://github.com/supdger/sandadmin/pull/96) 组织上下文/分片解析接口 | TenantContextProviderInterface、SandIAM SDK 注入点、全局作用域/前缀机制测试、两租户越权矩阵 | 待核算 |

### 四 业务基础能力与页面

项数 22；已完成 3；可核算剩余 21–38.5 人天；待核算 6 项（B11、B12、B15、N-b、N-p、A6）。

| # | 项 | 原人天 | 需建库 | DDL/迁移 | 核心功能 | 未拍板 | 状态与 PR 证据 | 剩余什么 | 剩余人天 |
|---|---|---:|---|---|---|---|---|---|---:|
| B11 | 定时调度器 | 2.5 | 是 | 是 | 是 | 否 | 部分完成：主干已有 ScheduleClaim 等（原拆分已记，未映射到单个 PR） | 执行记录、任务队列投递、列表/立即执行/执行记录接口、多进程同跑测试；准确剩余待核算 | 待核算 |
| B12 | 对象存储 | 2.5 | 签名下载要库 | 否 | 是 | 否 | 部分完成：本地存储已有；[PR #154](https://github.com/supdger/sandadmin/pull/154) 补单机拓扑启动守卫 | S3 兼容驱动、短时签名下载、多实例部署说明与完整自检 | 待核算 |
| B15 | 插件和升级闭环 | 4 | 是 | 否 | 是 | 否 | 部分完成：[PR #94](https://github.com/supdger/sandadmin/pull/94)/[PR #97](https://github.com/supdger/sandadmin/pull/97) 生命周期链、[PR #127](https://github.com/supdger/sandadmin/pull/127)/[PR #131](https://github.com/supdger/sandadmin/pull/131) 签名信任根、[PR #128](https://github.com/supdger/sandadmin/pull/128) SafeFs、[PR #138](https://github.com/supdger/sandadmin/pull/138) 真实 MySQL 装升卸证据 | 正式签名工具与密钥保管闭环、失败恢复、升级前备份/恢复、上一发布版到当前版端到端验证 | 待核算 |
| B16 | 设置与剩余契约 | 3.5 | 是 | 是（设置表） | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3.5 |
| N-b | PackageOps 承接 | 5.7–11.5 | 是 | 否 | 是 | 否 | 部分完成：[PR #94](https://github.com/supdger/sandadmin/pull/94)/[PR #97](https://github.com/supdger/sandadmin/pull/97) 五项子项有证据；[PR #127](https://github.com/supdger/sandadmin/pull/127)/[PR #131](https://github.com/supdger/sandadmin/pull/131) 补信任根、kid、吊销 | 真实签名工具/密钥保管闭环与失败恢复；12-01 总览只给出理论上限 3.2–6.5，且 [PR #131](https://github.com/supdger/sandadmin/pull/131) 已推进一部分，不能当准确剩余 | 待核算 |
| N-d | artd 残留页面搬迁 | 0.5–2 | **否**（用 msw mock） | 否 | 是 | 否 | 已完成：[PR #106](https://github.com/supdger/sandadmin/pull/106) | 无 | 0–0 |
| N-p | T-4 日志留存 | 0.5–1 | 是 | 否 | 是 | 否 | 部分完成：文件日志 [PR #89](https://github.com/supdger/sandadmin/pull/89)，留存修正 [PR #122](https://github.com/supdger/sandadmin/pull/122) | 库表日志清理、设置页 | 待核算 |
| N-q | T-7 分段上传 | 3–5 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3–5 |
| N-s | U-3 框架即 MCP 服务 | 4–7 | 部分 | 部分 | 是 | 否 | 已完成：[PR #100](https://github.com/supdger/sandadmin/pull/100) 在既有骨架上补齐业务工具集、权限门与审计 | 无；机器令牌和高危待确认请求分别仍在 A1/A2 | 0–0 |
| N-t | U-4 框架作 MCP 客户端 | 2–4 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2–4 |
| N-u | U-6 AI 改代码闭环 | 5–10（其中 2–3 已并入审计表 #5） | 部分 | 部分 | 是 | 否 | 部分完成：[PR #110](https://github.com/supdger/sandadmin/pull/110) 模块测试规范/样例、保留上一版与回退命令；[PR #152](https://github.com/supdger/sandadmin/pull/152) 补盲测流程 | 迁移回退验证（需库） | 1–3 |
| N-y | 附件分类和批量移动 | 2–4 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2–4 |
| N-z | Excel 通用导入 | 1–2 | 部分 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| N-aa | 通用助手 | 0.5–1 | 否 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| N-ac | 设置面板 | 0.5–1 | — | — | 是 | — | 已完成：[PR #86](https://github.com/supdger/sandadmin/pull/86) | 无 | 0–0 |
| AC-2 | 律序桌面端插座 | 3–6 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 3–6 |
| AC-13 | 用量计量、额度池、阈值事件 | 2–4 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 2–4 |
| A4 | MCP 客户端工具定义锁定 | 0.5–1 | 是 | 是 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| A6 | 插件契约测试、命名连接四规则 | 1.5–3 | 否 | 否 | 是 | 否 | 部分完成：[PR #101](https://github.com/supdger/sandadmin/pull/101) x-connections 与 M-05 四规则静态校验 | 装/升插件后契约测试钩子、运行期每连接账本/outbox/异步审计/连接预算验证 | 待核算 |
| A9 | 审计、日志、搜索写入接口 | 1.5–3 | 部分 | 部分 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5–3 |
| A19 | 导入导出转后台任务 | 0.5–1 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| A20 | 用量预留额度 | 0.5–1 | 是（共享计数） | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |

### 五 上线前关口（压测、故障演练、安全复查）

项数 24；已完成 7；可核算剩余 7.8–16.8 人天；待核算 7 项（B1、B13、B14、N-i、S-13、A10、A13）。

| # | 项 | 原人天 | 需建库 | DDL/迁移 | 核心功能 | 未拍板 | 状态与 PR 证据 | 剩余什么 | 剩余人天 |
|---|---|---:|---|---|---|---|---|---|---:|
| B1 | CI 门禁与契约入仓 | 2 | 是（CI 里的 PG 服务） | 否 | 否 | MySQL 一腿依赖 B18 | 部分完成：openapi 入仓已随 [PR #91](https://github.com/supdger/sandadmin/pull/91)；门禁骨架 [PR #81](https://github.com/supdger/sandadmin/pull/81)、PG 集成 [PR #136](https://github.com/supdger/sandadmin/pull/136)、MySQL 集成 [PR #140](https://github.com/supdger/sandadmin/pull/140) | PHP 8.5/PG18 原口径矩阵、其他四仓语法与现有测试、必过 check/仓库设置确认 | 待核算 |
| B13 | 审计查询、健康检查、监控、全局限流 | 3 | 是 | 否 | 是 | 否 | 部分完成：[PR #114](https://github.com/supdger/sandadmin/pull/114) live、[PR #139](https://github.com/supdger/sandadmin/pull/139) ready、[PR #118](https://github.com/supdger/sandadmin/pull/118) 可观测契约、[PR #137](https://github.com/supdger/sandadmin/pull/137) 登录/公开端点限流 | 审计/登录日志查询导出、monitor 端点、重接口和全局 IP 限流全量落地 | 待核算 |
| B14 | 安全基线收尾 | 2 | **否** | 否 | 是 | 否 | 部分完成：弱密码 [PR #84](https://github.com/supdger/sandadmin/pull/84)；Origin/CSRF/CORS [PR #107](https://github.com/supdger/sandadmin/pull/107)；审计 changes 脱敏 [PR #153](https://github.com/supdger/sandadmin/pull/153) | 通用日志/审计脱敏闭环、SQL 拼接静态检查并改掉现有拼接；原 2-J 切片 0.7–1，[PR #153](https://github.com/supdger/sandadmin/pull/153) 只能覆盖其中一部分 | 待核算 |
| N-r | T-8 TypePHP | 2–4 | 否（本地）；CI 在云上 | 否 | 否 | 否 | 已完成：前置 [PR #88](https://github.com/supdger/sandadmin/pull/88)；CI/门禁 [PR #81](https://github.com/supdger/sandadmin/pull/81) | 无 | 0–0 |
| N-i | N5 密钥加密和主密钥轮换 | 2–3 | 部分 | 否 | 是 | 否 | 部分完成：[PR #102](https://github.com/supdger/sandadmin/pull/102) KeyProvider 与 AES-256-GCM 字段加密无库部分 | crypto:rotate 对存量密文重加密、需加密字段接入真实持久化链路 | 待核算 |
| AC-7 | 本机并发闸 | 0.5–1 | 否 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1 |
| AC-11 | 密钥管理接口 | 1–2 | **否** | 否 | 是 | 否 | 已完成：[PR #102](https://github.com/supdger/sandadmin/pull/102) | 无 | 0–0 |
| AC-12 | 压测与门禁数字 | 1.5–3 | 是 | 否 | 否 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5–3 |
| S-4 | 中间件链生产守卫 | 1–2 | 部分 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| S-6 | 数据库账号五类和 TLS 强制 | 1–2 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1–2 |
| S-7 | 插件信任边界 | 1.5–3 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 1.5–3 |
| S-8 | 插件签名密钥管理 | 0.5–1 | 否（文档） | 否 | 是 | 否 | 已完成：规范 [PR #103](https://github.com/supdger/sandadmin/pull/103)；信任根/验签/吊销 [PR #127](https://github.com/supdger/sandadmin/pull/127)、[PR #131](https://github.com/supdger/sandadmin/pull/131) | 无（正式签名工具和密钥保管闭环仍记 N-b/B15，不在本行重复） | 0–0 |
| S-9 | 备份与审计日志最低配置 | 0.5–1.5 | 是 | 否 | 是 | 否 | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.5–1.5 |
| S-10 | 漏洞响应合规 OSS-01/02 | 0.3–0.5 | **否** | 否 | 否 | 否 | 已完成：[PR #103](https://github.com/supdger/sandadmin/pull/103) | 无 | 0–0 |
| S-12 | Webhook 安全三件 | 2–4 | 部分 | 部分 | 是 | 否 | 部分完成：[PR #117](https://github.com/supdger/sandadmin/pull/117) 完成出站 SSRF 校验组件 | 端点密钥加密轮换 0.5–1 + 按端点隔离熔断配额 0.5–1.5 | 1–2.5 |
| S-13 | 供应链门禁 | 2–4 | 否（本地） | 否 | 否 | EOL 矩阵含 **MySQL 版本** | 部分完成：[PR #81](https://github.com/supdger/sandadmin/pull/81) dependency-audit/SBOM/provenance，[PR #129](https://github.com/supdger/sandadmin/pull/129) 审计例外，[PR #150](https://github.com/supdger/sandadmin/pull/150) 修复共同失败点 | 安装闸 SBOM 检查、EOL 矩阵、UPSTREAM 登记、Dependabot 与分支保护设置；无官方切片 | 待核算 |
| A8 | 生产回滚口径 | 0.5–1 | 是 | 否 | 是 | 否 | 未开始；[PR #111](https://github.com/supdger/sandadmin/pull/111) 只提供迁移执行器前置，生产拒 down 与 sudo 窗口未证 | 全部 | 0.5–1 |
| A10 | 门禁自保护 | 1–2 | 否 | 否 | 否 | 否 | 部分完成：[PR #81](https://github.com/supdger/sandadmin/pull/81) CODEOWNERS、基线/豁免只减不增检查 | 删改测试断言打标签禁自批、机器可读报告口径确认 | 待核算 |
| A12 | 测试判定口径 | 1.5–3 | **否**（Playwright 冒烟用 mock） | 否 | 否 | 否 | 已完成：[PR #104](https://github.com/supdger/sandadmin/pull/104) | 无 | 0–0 |
| A13 | 恢复点检查接口 | 0.5–1 | 是 | 否 | 是 | 否 | 部分完成：[PR #111](https://github.com/supdger/sandadmin/pull/111) 有 RecoveryPointProvider/ManualRecoveryPoint 并要求恢复点 | 现场 pg_dump/mysqldump 导出实现、恢复点写审计的完整闭环 | 待核算 |
| A14 | 门禁快慢两级 | 0.5–1 | 是（CI） | 否 | 否 | MySQL 版本 | 已完成：[PR #81](https://github.com/supdger/sandadmin/pull/81) 快/慢档，[PR #136](https://github.com/supdger/sandadmin/pull/136) PG 集成，[PR #140](https://github.com/supdger/sandadmin/pull/140) MySQL 集成转真实执行；main 慢档为每日三库矩阵 | 无 | 0–0 |
| A15 | MySQL 8.0.x 安装警告 | 0.3–0.5 | 否 | 否 | 否 | **MySQL 版本** | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0.3–0.5 |
| A16 | 单机文件存储例外 | 0.3–0.5 | **否** | 否 | 是 | 否 | 已完成：[PR #154](https://github.com/supdger/sandadmin/pull/154) | 无 | 0–0 |
| A22 | bot 审批口径 | 0–0.3 | 否 | 否 | 否 | **要人定名单**（11-19 已改为 Opus 审计视同批准，名单仍未成文） | 未开始；未查到 2026-11-19 后合入 main 的同范围 PR | 全部 | 0–0.3 |

## 2.0 无库任务总表刷新（执行切片，不重复计入五组合计）

| 序 | 任务名 | 来源行 | 原剩余人天 | 模型 | 状态与 PR 证据 | 剩余什么 |
|---|---|---|---:|---|---|---|
| 2-A | crypto-keyprovider-1119 | v4:614、v4:1121（N5 无库部分） | 2–3.5 | SWE-2 | 已完成：[PR #102](https://github.com/supdger/sandadmin/pull/102) | 无 |
| 2-B | test-gate-1119 | v4:1153（A12） | 1.5–3 | SWE-2 | 已完成：[PR #104](https://github.com/supdger/sandadmin/pull/104) | 无 |
| 2-C | ai-loop-rollback-1119 | v4:655（U-6 无库部分） | 1.5–3 | SWE-2 | 已完成：[PR #110](https://github.com/supdger/sandadmin/pull/110) | 父行 N-u 的需库迁移回退验证不在本无库切片内 |
| 2-D | security-docs-1119 | v4:1118（N1）、v4:633、v4:630 | 1.3–2.5 | SWE-2 | 已完成：[PR #103](https://github.com/supdger/sandadmin/pull/103) | 无 |
| 2-E | table-io-1119 | v4:660、v4:1123（N7） | 1.2–2 | SWE-2 | 未开始 | 模板、解析校验、逐行报错、按资源登记、导出转义与静态检查 |
| 2-H | middleware-chain-guard-1119 | v4:626 | 1–2 | SWE-2 | 未开始 | 启动断言器、装/升插件后必跑接入点；旧 JWT→401 断言依赖会话 |
| 2-G | http-security-mw-1119 | v4:1119（N3）、缺口:652（B14 的 Origin 和跨域部分） | 1–1.8 | SWE-2 | 已完成：[PR #107](https://github.com/supdger/sandadmin/pull/107) | 无 |
| 2-H2 | audit-sink-1119 | v4:1150（A9 无库部分） | 1–1.5 | SWE-2 | 未开始 | AuditSinkInterface、异步批量、防篡改链接口层与非库实现；[PR #153](https://github.com/supdger/sandadmin/pull/153) 只是审计 changes 脱敏，不是写入接口 |
| 2-I | artd-residue-1119 | v4:575 | 0.5–2 | SWE-2 | 已完成：[PR #106](https://github.com/supdger/sandadmin/pull/106) | 无 |
| 2-K | gate-selfguard-1119 | v4:1151（A10 无库部分） | 0.7–1.5 | SWE-2 | 部分完成：[PR #81](https://github.com/supdger/sandadmin/pull/81) CODEOWNERS 与只减不增检查 | 机器可读报告口径确认；删改断言打标签禁自批属 Actions/仓库设置 |
| 2-J | redact-sqlcheck-1119 | 缺口:652（B14 的脱敏和 SQL 拼接检查） | 0.7–1 | SWE-2 | 部分完成：[PR #153](https://github.com/supdger/sandadmin/pull/153) 审计 changes 脱敏 | 通用日志脱敏闭环、SQL 拼接静态检查并改掉现有拼接 |
| 2-L | outbound-guard-1119 | v4:635（WH-01 校验组件）、鉴权 R61 | 0.5–1 | SWE-2 | 已完成：[PR #117](https://github.com/supdger/sandadmin/pull/117) | 无 |
| 2-M | typephp-ci-1119 | v4:651（T-8 剩余） | 0.5–1 | SWE-2 | 已完成：[PR #81](https://github.com/supdger/sandadmin/pull/81) | 无 |
| 2-N | id-generator-1119 | v4:605（发号器部分） | 0.3–0.7 | SWE-2 | 已完成：[PR #105](https://github.com/supdger/sandadmin/pull/105) | 无 |
| 2-O | agents-md-1119 | v4:576（D 节必改 6） | 0.5 | SWE-2 | 已完成：[PR #151](https://github.com/supdger/sandadmin/pull/151) | 父行 N-e 的更广泛文档项不因此全完 |
| 2-P | single-node-storage-1119 | v4:1157（A16） | 0.3–0.5 | SWE-2 | 已完成：[PR #154](https://github.com/supdger/sandadmin/pull/154) | 无 |
| 2-Q | ai-context-pack-1119 | v4:1164（A23） | 0.3–0.5 | SWE-2 | 已完成：[PR #108](https://github.com/supdger/sandadmin/pull/108) | 无 |

## feat/fe-batch1a-1129 已合并但尚未进 main 的页面证据

| 切片 | 状态与 PR 证据 | 剩余什么 | 人天 |
|---|---|---|---|
| 第一批后台页面完整度改版 | 部分完成：[PR #146](https://github.com/supdger/sandadmin/pull/146)、[PR #147](https://github.com/supdger/sandadmin/pull/147)、[PR #149](https://github.com/supdger/sandadmin/pull/149) 已合进 `feat/fe-batch1a-1129`；[PR #148](https://github.com/supdger/sandadmin/pull/148) 是发布剔除基础设施修正 | 合进 main、真实接口替换 mock、完整产品/UX 验收、第一批之外页面；原清单没有页级人天表 | 待核算 |

说明：上述 feat 分支证据不计入“已完成”，也不计入五组项数与人天；它只说明页面线已有在途成果。[PR #141](https://github.com/supdger/sandadmin/pull/141) 及 [PR #142](https://github.com/supdger/sandadmin/pull/142)、[PR #143](https://github.com/supdger/sandadmin/pull/143)、[PR #144](https://github.com/supdger/sandadmin/pull/144)、[PR #145](https://github.com/supdger/sandadmin/pull/145) 未在 merged 清单内，不按完成证据使用。

## 合并了但仍待核算或只作外围证据的主要 PR

- 已在行内引用：[PR #81](https://github.com/supdger/sandadmin/pull/81)、[PR #94](https://github.com/supdger/sandadmin/pull/94)、[PR #96](https://github.com/supdger/sandadmin/pull/96)、[PR #100](https://github.com/supdger/sandadmin/pull/100)、[PR #101](https://github.com/supdger/sandadmin/pull/101)、[PR #102](https://github.com/supdger/sandadmin/pull/102)、[PR #103](https://github.com/supdger/sandadmin/pull/103)、[PR #104](https://github.com/supdger/sandadmin/pull/104)、[PR #105](https://github.com/supdger/sandadmin/pull/105)、[PR #106](https://github.com/supdger/sandadmin/pull/106)、[PR #107](https://github.com/supdger/sandadmin/pull/107)、[PR #108](https://github.com/supdger/sandadmin/pull/108)、[PR #110](https://github.com/supdger/sandadmin/pull/110)、[PR #111](https://github.com/supdger/sandadmin/pull/111)、[PR #117](https://github.com/supdger/sandadmin/pull/117)、[PR #127](https://github.com/supdger/sandadmin/pull/127)、[PR #128](https://github.com/supdger/sandadmin/pull/128)、[PR #131](https://github.com/supdger/sandadmin/pull/131)、[PR #136](https://github.com/supdger/sandadmin/pull/136)、[PR #137](https://github.com/supdger/sandadmin/pull/137)、[PR #138](https://github.com/supdger/sandadmin/pull/138)、[PR #139](https://github.com/supdger/sandadmin/pull/139)、[PR #140](https://github.com/supdger/sandadmin/pull/140)、[PR #150](https://github.com/supdger/sandadmin/pull/150)、[PR #151](https://github.com/supdger/sandadmin/pull/151)、[PR #152](https://github.com/supdger/sandadmin/pull/152)、[PR #153](https://github.com/supdger/sandadmin/pull/153)、[PR #154](https://github.com/supdger/sandadmin/pull/154)、[PR #155](https://github.com/supdger/sandadmin/pull/155)、[PR #157](https://github.com/supdger/sandadmin/pull/157)。
- 未找到可逐行折算到本清单的 merged PR：[PR #113](https://github.com/supdger/sandadmin/pull/113)、[PR #114](https://github.com/supdger/sandadmin/pull/114)、[PR #115](https://github.com/supdger/sandadmin/pull/115)、[PR #116](https://github.com/supdger/sandadmin/pull/116)、[PR #118](https://github.com/supdger/sandadmin/pull/118)、[PR #120](https://github.com/supdger/sandadmin/pull/120)、[PR #122](https://github.com/supdger/sandadmin/pull/122)、[PR #123](https://github.com/supdger/sandadmin/pull/123)、[PR #124](https://github.com/supdger/sandadmin/pull/124)、[PR #125](https://github.com/supdger/sandadmin/pull/125)、[PR #126](https://github.com/supdger/sandadmin/pull/126)、[PR #130](https://github.com/supdger/sandadmin/pull/130)、[PR #132](https://github.com/supdger/sandadmin/pull/132)、[PR #133](https://github.com/supdger/sandadmin/pull/133)、[PR #134](https://github.com/supdger/sandadmin/pull/134)、[PR #135](https://github.com/supdger/sandadmin/pull/135)。其中 [PR #132](https://github.com/supdger/sandadmin/pull/132) kill -9 自愈验收与 [PR #133](https://github.com/supdger/sandadmin/pull/133) 优雅排空属于故障演练/发版安全方向，但原清单没有同范围人天行，不能编数。
- [PR #150](https://github.com/supdger/sandadmin/pull/150) 只修复依赖审计共同失败点并升级 dompurify，可作 S-13 证据之一但不能单独折算；[PR #157](https://github.com/supdger/sandadmin/pull/157) 只统一审计写入口径文档，不实现 A9。

## 待申请收费模型

本轮按目录规则只使用免费 `swe-2-1-high`，没有需要收费模型才能完成的环节；未申请。

=== RUN COMPLETE ===
