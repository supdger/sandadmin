# MCP 与 AI 工具调用威胁模型

范围：框架对外 MCP 服务（开发构建 dev 端点 + 设计中的生产机器令牌
面）、MCP 工具三档执行模型、幂等与待确认请求、框架作为客户端调用
外部 MCP 服务（U-4，未实现）、AI 工具调用链路上的提示注入与不可信
输入。参考：`.agents/skills/sandadmin1x-ai-loop/references/mcp.md`（U-3
双向约定全文）、`server/docs/mcp-dev.md`（dev 端点接入说明）。共同
口径见 `README.md`。

## 一、核心前提

- MCP 不是后门、不是特权通道：MCP 上的每次操作与后台界面同动作走
  同一套权限码、同一套审计、同一份契约信封；AI 经 MCP 能做的事 =
  该身份在界面上能做的事，一件不多（`mcp.md` 第一节）。
- AI 客户端（LLM 驱动的 MCP 客户端）是**可被提示注入操纵的调用方**：
  它读到的任何内容（工具描述、外部数据、MCP 返回）都可能改写它
  接下来要发起的调用。因此「AI 发起」不等于「人批准」，高危写必须
  由人在后台过 sudo 批准，且批准时重算参数摘要（OWASP LLM06:2025
  Excessive Agency 口径，
  `https://genai.owasp.org/llmrisk/llm062025-excessive-agency/`，
  `mcp.md` 第二节待确认请求批准规则）。
- 外部 MCP 服务及其返回是**不可信输入**（`mcp.md` 第三节）：工具
  清单可能被投毒、返回值可能是攻击载荷。

## 二、非目标

- 不分析 SandAI 插件的业务工具（知识库/对话/提示词）——且按 M-04
  约定租户数据类工具一期不经框架 MCP 暴露。
- 不分析 AI 上游模型供应商本身的安全；出网 SSRF 通用面只在与 MCP
  出网交叉处引用（#117 未合并）。
- 不分析 dev 端点之外的有状态 MCP 传输（一期不做，`mcp.md` M-03）。

## 三、攻击者画像

| 攻击者 | 能力 | 目标 |
| --- | --- | --- |
| 提示注入者 | 在 AI 可读内容里埋指令（工单内容、外部 MCP 返回、工具描述） | 操纵 AI 发起越权/高危调用 |
| 盗令牌者 | 拿到 dev 令牌或未来的机器令牌明文 | 以机器身份批量调用 |
| 恶意/被控外部 MCP 服务 | 篡改工具清单、返回攻击载荷 | 工具投毒、数据污染、SSRF 跳板 |
| 低权限机器身份持有者 | 合法 narrow scope 令牌 | scope 放大、直执高危、自我批准 |
| 滥用自动化的内部人员 | 合法高权限令牌 | 绕过人工审批与审计留痕要求 |

## 四、信任边界图

```mermaid
flowchart LR
    subgraph 客户端[MCP 客户端域 含可被提示注入的 AI]
        ai[AI 客户端 Claude Code/Devin 等]
        script[自动化脚本]
    end
    subgraph 内核[Webman 内核]
        gate[McpGate 回环+无转发头+Origin]
        verify[DevTokenVerifier / 未来机器令牌]
        kernel[McpKernel 权限码+三档+限流+审计]
        biz[KernelBizGateway 内闸 actor.can]
        pending[待确认请求+人批准 未实现]
    end
    subgraph 业务[v1 业务能力域]
        v1[v1 接口同一套权限与审计]
    end
    subgraph 外部[外部 MCP/AI 上游 不可信]
        extmcp[外部 MCP 服务]
        llm[AI 模型上游]
    end
    ai -->|Bearer+回环 仅 dev| gate
    script -->|机器令牌 未实现| gate
    gate --> verify --> kernel --> biz --> v1
    kernel -.高危永不直执 只生成.-> pending
    pending -->|人批准+sudo+摘要重算| v1
    v1 -->|统一出网 未实现| extmcp
    extmcp -.返回是不可信输入.-> v1
```

## 五、资产清单

| 资产 | 所有者 | 机密性 | 完整性 | 可用性 | 存放位置 | 泄露后果 | 篡改后果 | 不可用后果 |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| dev 令牌（SAND_MCP_DEV_TOKEN） | 部署方/内核 | 高 | 中 | 低 | server/.env（仅开发构建） | 本机开发面被调用 | 令牌被替换 | dev 面不可用 |
| 机器令牌摘要与 scope | 内核 | 高 | 极高 | 中 | sand_system_api_token（未建表） | 自动化身份被盗 | scope 放大/令牌复活 | 集成停摆 |
| 工具登记表（权限码映射） | 内核 | 低 | 极高 | 高 | BusinessCatalog 手工登记/未来 OpenAPI x-mcp 生成物 | 无 | 工具绑错权限码=越权通道 | 工具不可用 |
| 待确认请求参数与摘要 | 内核 | 中 | 极高 | 中 | sand_system_lifecycle_request 形状复用（未实现） | 高危操作意图泄露（低危） | 批准后参数被换=审批失效 | 高危操作无法执行 |
| MCP 审计行 | 内核 | 中 | 高 | 中 | 当前 PSR-3 security 通道；设计：库表 | 操作情报泄露 | 抵赖 | 无法取证 |
| 幂等键与首次执行结果 | 内核 | 中 | 高 | 中 | 当前进程内/库表（持久幂等未接通） | 低 | 重复执行/重放错乱 | 重试语义失效 |
| 外部 MCP 凭据 | 内核 | 极高 | 高 | 中 | 设计：N5 加密进密钥体系（未实现） | 第三方服务被盗用 | 调用被转向 | 外部集成不可用 |

## 六、安全不变量清单

| 编号 | 不变量 | 违反后果 | 检验形式 | 检验位置/用例 | 现状 |
| --- | --- | --- | --- | --- | --- |
| MCP-INV-1 | dev 端点按失败类型分级响应、不暴露「这里有 MCP」：令牌未配置或非回环/带转发头（`!DevTokenVerifier::configured() || !McpGate::remoteAllowed()`）一律 404；通过前两道后 Origin 不在白名单返 **403 MCP_ORIGIN_REJECTED**（非 404）；Bearer 令牌无效返 401 MCP_UNAUTHORIZED | 开发面成生产旁路 | 测试 | `server/plugin/sandadmin/src/Http/McpController.php:58-72`（404 在 :60、403 在 :65、401 在 :71）；`server/plugin/sandadmin/src/Infra/Mcp/McpGate.php:22-58`；`server/docs/mcp-dev.md:8-18` | main 已落地 |
| MCP-INV-2 | dev 链只存在于开发构建：发布制品剔除标记、生产配置 SAND_MCP_DEV_TOKEN 被 ProductionDebugGuard 拒启 | dev 通道溜进生产 | 构建门禁 + 启动断言 | `server/docs/mcp-dev.md:120-136`；`server/plugin/sandadmin/src/Infra/Mcp/DevTokenVerifier.php`（DevBuild::enabled 判定） | main 已落地 |
| MCP-INV-3 | 凭据能力封顶：dev 令牌权限不超过开发账号；机器令牌实际权限 = 账号权限 ∩ scope，scope 只缩不放 | 机器通道成特权后门 | 测试 | `server/plugin/sandadmin/src/Infra/Mcp/DevTokenVerifier.php:18-20` 注释与语义；收窄实现 `server/plugin/sandadmin/src/Infra/Mcp/Biz/OrgActorSource.php:41-49`（收窄后 is_super 落 false） | 部分：收窄逻辑在 main，机器令牌未实现 |
| MCP-INV-4 | 高危写永不直接执行——任何身份、任何 scope，只生成待确认请求 | AI/自动化直执高危 | 测试 | `server/plugin/sandadmin/src/Application/Mcp/McpKernel.php:70-76` MCP_HIGH_RISK_CLOSED | main 已落地（本期形态：返回待确认形状占位；完整状态机未实现） |
| MCP-INV-5 | 普通写必带幂等键（≤255 字符）、支持 dry_run | AI 重试重复执行 | 测试 | `McpKernel.php:77-89`、`:98-110` | main 已落地（持久幂等存储未接通，见 MCP-T1） |
| MCP-INV-6 | 权限双闸：McpKernel scope 检查为外闸、actor.can 与人工同一判定为内闸，两层都过才执行 | 单层失守即越权 | 测试 | `server/plugin/sandadmin/src/Infra/Mcp/Biz/KernelBizGateway.php:20-28` 头注与 `call` | main 已落地 |
| MCP-INV-7 | 工具显式登记：工具集 ⊆ 接口能力集，无对应权限码的动作不进清单；不反射不扫描 | 影子工具绕过权限面 | 测试 + 契约门禁（设计） | 当前手工登记 `server/plugin/sandadmin/src/Infra/Mcp/Biz/BusinessCatalog.php`；契约测试逐行对照 openapi.yaml；x-mcp 生成物门禁为设计（Q3） | 部分：手工登记在 main，构建期生成未落地 |
| MCP-INV-8 | 审计每次调用：工具名/档位/幂等键/参数 sha256 摘要/结果/耗时/IP；参数原文与令牌不落审计 | 无法取证或审计成泄露源 | 测试 | `McpKernel.php:48-59`；`server/plugin/sandadmin/src/Infra/Mcp/LogAuditSink.php`（脱敏字段契约） | main 已落地（落 PSR-3 通道；库表审计未实现） |
| MCP-INV-9 | 生产 MCP 默认关：mcp.write_enabled 默认关、开关变更走 sudo+审计；签发写 scope 令牌等三动作要求 TOTP | 默开的写面被直接扫到 | 测试 + 配置检查（设计） | 规范 `mcp.md` 第二节；实现未落地 | 设计已定但未落地 |
| MCP-INV-10 | 外部 MCP 返回不直接拼 SQL、不进模板、不当权限判定依据，进业务前过 schema 校验 | 不可信输入直进内核 | 测试 + 静态检查（设计） | 规范 `mcp.md` 第三节；外部 MCP 客户端未实现 | 设计已定但未实现 |

## 七、STRIDE 逐项分析

### Spoofing 仿冒

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-S1 |
| STRIDE | Spoofing |
| 场景 | dev 令牌被猜出/泄露后远程调用；或非回环来源经转发头伪装本机 |
| 攻击者/前置条件 | 外部攻击者；需网络可达或令牌泄露 |
| 受影响资产/边界 | dev 工具面；客户端→内核边界 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | 令牌至少 16 位+hash_equals 比较 `server/plugin/sandadmin/src/Infra/Mcp/DevTokenVerifier.php:39-63`；回环+转发头即拒+Origin 白名单 `McpGate.php`；令牌未配置/非回环/带转发头即 404 不暴露存在、Origin 越白名单 403、令牌无效 401 的分级拒绝 `McpController.php:58-72`；凭据限流每桶 60/分 `McpController.php:69-72` |
| 缺口 | 现状缺口：令牌静态存放在 .env、无轮换机制（dev 面可接受）；机器令牌（sand_system_api_token）未实现，生产机器身份整体缺位——当前任何「生产用 MCP」都无从谈起，这是设计内状态不是漏洞，但要防止有人用 dev 面顶生产（MCP-INV-2 兜底）。规模化后新增缺口：多实例下机器令牌的限流独立桶必须共享计数（见 MCP-D1） |
| 归属 | 1.0（机器令牌随 HR4-a/MCP M-01 落地） |
| 验证/门禁 | 弱令牌拒绝、转发头拒绝、非回环 404、生产制品 grep 零残留的构建门禁 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-S2 |
| STRIDE | Spoofing |
| 场景 | 身份落到错误账号：MCP 身份 username 匹配大小写/重名错乱，或停用/删号账号的身份继续有效 |
| 攻击者/前置条件 | 持旧凭据者 |
| 受影响资产/边界 | 身份资产 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06） |
| 现有防护 | 按 username 落账号只看 delete_time `server/plugin/sandadmin/src/Infra/Mcp/Biz/OrgActorSource.php:27-36` |
| 缺口 | 现状缺口：OrgActorSource 头注自认「账号停用的联动失效随机器令牌（authz_version）接通时补齐」——即当前 dev 面停用账号不联动失效（dev 面可接受，生产机器令牌落地时必须带联动）；username 匹配在 PG 用 lower() 比较，MySQL 侧 collation 差异需在双库契约测试覆盖。规模化后新增缺口：无额外 |
| 归属 | 1.0（随机器令牌接通） |
| 验证/门禁 | 停用/删号账号令牌立即失效的双库契约测试 |

### Tampering 篡改

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-T1 |
| STRIDE | Tampering |
| 场景 | 幂等重放错乱：同键不同参数的重放被执行；或崩溃后幂等记录丢失导致重复执行（AI 客户端重试是常态行为） |
| 攻击者/前置条件 | 失控或恶意的自动化客户端 |
| 受影响资产/边界 | 业务数据完整性 |
| #109 编号 | A4、Q3 |
| 3k 高危编号 | 无直接对应 |
| 现有防护 | 幂等键强制+长度上限 `server/plugin/sandadmin/src/Application/Mcp/McpKernel.php:77-79,98-110`；McpKernel 头注自认「与 v1 写接口同一套幂等存储的接通在 sand_system_api_token 落地时做」（`McpKernel.php:22-26`）；v1 侧库表幂等已有实现（`server/plugin/sandadmin/src/Infra/Idempotency/PdoIdempotencyStore.php`，文件面上传在用） |
| 缺口 | 现状缺口：MCP 写工具的幂等**键必查但不持久**——当前 dev 面 write 工具是跑测试/门禁类幂等天然安全的操作，风险被压住；生产业务写工具上线前持久幂等必须接通，否则 AI 重试语义=重复写。规模化后新增缺口：多实例下进程内任何幂等状态都失效，必须库表/共享存储 |
| 归属 | 1.0（随机器令牌落地接通） |
| 验证/门禁 | 同键重复提交返回原结果不新建记录的契约测试（A4 验收口径） |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-T2 |
| STRIDE | Tampering |
| 场景 | 批准页摘要篡改：待确认请求生成后、批准前参数被改（库写、重提交覆盖），批准人批的是 A、执行的是 B |
| 攻击者/前置条件 | 能写库或重发请求的攻击者；提示注入操纵 AI 重新生成近似请求 |
| 受影响资产/边界 | 高危操作面 |
| #109 编号 | X1、A4 |
| 3k 高危编号 | 无直接对应（属 OWASP LLM06 面，3k 原子项无此条目） |
| 现有防护 | 设计三条（`mcp.md` 第二节）：生成时固定参数摘要（规范化 JSON sha256）→批准时记录→执行时按批准那一刻重算比对，变了即作废重批；批准人须持该动作权限码；批准接口只认人工会话+sudo，Bearer 403 |
| 缺口 | 现状缺口：待确认请求状态机整体**未实现**（McpKernel 只返回占位形状 `McpKernel.php:70-76`）；摘要重算逻辑不存在。注意：「批准页摘要重算」防的是批准-执行间的篡改，防不了批准人自己被诱导——所以完整显示全部参数（不截断）同样是硬要求。规模化后新增缺口：审批量增大后「顺手批」风险上升，需评估高危操作的二次确认成本与批量批准禁令 |
| 归属 | 1.0（高危写随生产 MCP 开放前必须落地） |
| 验证/门禁 | 参数变更后执行拒绝用例；批准页全参数渲染的契约；Bearer 批准 403 用例 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-T3 |
| STRIDE | Tampering |
| 场景 | 工具描述/登记表投毒：工具清单被篡改绑定更宽的权限码或错误路由；外部 MCP 服务悄悄改工具清单加工具（供应链投毒面） |
| 攻击者/前置条件 | 能改登记表或控制外部 MCP 服务的人 |
| 受影响资产/边界 | 工具注册表资产 |
| #109 编号 | E2、Q3 |
| 3k 高危编号 | S6（HR1/M-05）供应链面的同族威胁 |
| 现有防护 | 对内：手工登记表+契约测试逐行对照 openapi.yaml `server/plugin/sandadmin/src/Infra/Mcp/Biz/BusinessCatalog.php` 头注；设计：x-mcp 构建期生成+生成物不一致门禁失败（Q3）。对外（设计 `mcp.md` 第三节）：登记时保存工具清单与内容摘要哈希，每次连接比对，变了自动停用待人工复核 |
| 缺口 | 现状缺口：x-mcp 构建期生成未落地，手工登记表与契约的一致性靠契约测试——该测试覆盖完整性需复核（未逐行验证）；外部 MCP 客户端与工具定义锁定全部未实现。规模化后新增缺口：外部服务增多后人工复核成为瓶颈，需审批面支持 |
| 归属 | 拆分定案：对内登记表投毒面（x-mcp 构建期生成+生成物不一致门禁，Q3）归 **1.0**；外部 MCP 客户端工具定义锁定（清单哈希比对+变更自动停用+人工复核）归 **1.1**——理由：首期先完成对内 MCP 高危链（机器令牌/幂等/批准面），外部客户端本身依赖统一出网入口与凭证体系（U-4 前置），在二者落地前锁定机制无承载对象；以后补的代价=外部客户端接入时同步带上锁定机制即可，属客户端侧增强、契约与登记表结构不变，不推翻已交付内容 |
| 验证/门禁 | 登记表与 openapi.yaml 不一致即失败的契约测试；外部服务工具清单变更自动停用用例 |

### Repudiation 抵赖

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-R1 |
| STRIDE | Repudiation |
| 场景 | AI/自动化操作事后无法与人操作区分；或审计缺字段（无 channel、无幂等键、无参数摘要）导致无法还原现场 |
| 攻击者/前置条件 | 滥用自动化的内部人员 |
| 受影响资产/边界 | MCP 审计行 |
| #109 编号 | X2、O1 |
| 3k 高危编号 | 无直接对应 |
| 现有防护 | 审计字段含工具名/档位/幂等键/参数摘要/结果/耗时/IP `server/plugin/sandadmin/src/Application/Mcp/McpKernel.php:48-59`；设计要求 channel='mcp' 通道标记与人操作可分查、进安全日志留存 ≥183 天（`mcp.md` 第二节身份与审计） |
| 缺口 | 现状缺口：当前审计落 PSR-3 日志通道（`server/plugin/sandadmin/src/Infra/Mcp/LogAuditSink.php`），库表审计与 channel 标记的落库形态未实现；审计记账失败被吞掉不反噬调用（LogAuditSink 设计如此）——审计通道故障时操作照跑、痕迹不留，需要审计通道自身的故障告警（O4）。规模化后新增缺口：审计量增大后 PSR-3 通道不可查，库表/WORM  sink（X2）成刚需 |
| 归属 | 1.0（随 X2 AuditSink 库表落地） |
| 验证/门禁 | 审计行五要素（channel/工具/档位/键/摘要）契约测试；审计通道故障告警规则 |

### Information Disclosure 信息泄露

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-I1 |
| STRIDE | Information Disclosure |
| 场景 | 读类工具返回越权内容：表结构/日志/系统设置未经权限码过滤；日志检索结果含密钥材料（脱敏遗漏）；工具错误回显内部细节 |
| 攻击者/前置条件 | 低权限令牌持有者；提示注入操纵 AI 读取并外泄 |
| 受影响资产/边界 | 系统元数据、日志内容、设置项 |
| #109 编号 | X1、X2、O1 |
| 3k 高危编号 | S5（M-04）脱敏部分、S2（HR4-b/M-07）过滤部分 |
| 现有防护 | dev_recent_errors 命中行脱敏（密钥键值/Bearer/长十六进制/手机号/邮箱打码，`server/docs/mcp-dev.md:95-96`）；读类按权限码过滤可见性的设计（`mcp.md` 查询类表）；MCP_FORBIDDEN 外闸 `McpKernel.php:67-69` |
| 缺口 | 现状缺口：当前 dev 身份 permissions=['*']（不超开发账号但等于开发账号全量）——dev 面读类返回不做行级过滤，这在单机 dev 可接受；生产面「按调用方权限码过滤」未见实现；日志检索必须走 SearchInterface 不拼 SQL（M-08）未实现。规模化后新增缺口：无额外 |
| 归属 | 1.0（随生产 MCP 开放） |
| 验证/门禁 | 越权读取过滤用例；脱敏 fixture 零命中回归（含日志检索路径） |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-I2 |
| STRIDE | Information Disclosure |
| 场景 | 提示注入驱动的数据外泄：AI 读到恶意指令后主动调用读类工具把敏感内容拉进对话上下文，再经外部通道（外部 MCP/AI 上游）带出 |
| 攻击者/前置条件 | 提示注入者；不需任何账号 |
| 受影响资产/边界 | 全部可读数据；内核→外部服务边界 |
| #109 编号 | X1（其余无直接对应；提示注入属 OWASP LLM 风险面，#109 无对应条目） |
| 3k 高危编号 | 无直接对应（提示注入为 3k 原子项外新增面） |
| 现有防护 | 边界组合：权限码过滤（同 MCP-I1）+ scope 收窄（MCP-INV-3）+ 读类不直出敏感列的设计；外发侧：统一出网（#117 **PR 未合并**） |
| 缺口 | 现状缺口：这是 AI 时代的结构性风险，技术控制只能压不能消——scope 最小化、读类过滤、审计可查是唯一现实防线；「AI 客户端读取的内容回流到哪个上游」不在内核控制面内，必须在接入指南中写明部署方责任。规模化后新增缺口：上游模型与外部服务增多后回流路径增多 |
| 归属 | 1.0 部分（scope/过滤/审计）；残余风险接受——接受人=技术总监，补偿控制=最小 scope+审计+接入指南，**接受期限=至生产 MCP 首次对外开放评审（生产机器令牌与批准面落地验收时）**，复审触发=首例注入事件、审批面定稿，二者任一先到即提前复审 |
| 验证/门禁 | 读类工具敏感列脱敏用例；审计可按 channel+凭据回放全部读取行为 |

### Denial of Service 拒绝服务

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-D1 |
| STRIDE | Denial of Service |
| 场景 | 调用洪峰耗尽工具执行能力：AI 循环重试、失控脚本高频调用；限流计数被多 worker 分摊绕过（进程内计数） |
| 攻击者/前置条件 | 失控/恶意客户端 |
| 受影响资产/边界 | MCP 面与宿主整体可用性 |
| #109 编号 | T1、A8 |
| 3k 高危编号 | R5（HR7/M-17） |
| 现有防护 | 每凭据 60/分+每工具 30/分固定窗口 `server/plugin/sandadmin/src/Http/McpController.php:69-95`、`server/config/mcp.php`；执行超时 phpunit 120s/pre-merge 180s；argv 固定不过 shell（`server/docs/mcp-dev.md:127-129`） |
| 缺口 | 现状缺口：`WindowRateLimiter` 是**进程内**限流（`server/plugin/sandadmin/src/Infra/Mcp/WindowRateLimiter.php` 头注自认「每个 worker 独立计数」）——多 worker 下实际限额 = 配置 × worker 数，dev 单机可接受，生产必须换共享存储实现（T1 禁进程内近似）；长任务（120-180s）占用 worker 连接，并发上限无闸。规模化后新增缺口：多实例部署下共享计数是硬前提（已在 T1 口径内） |
| 归属 | 1.0（随 HR7/M-17 共享限流落地） |
| 验证/门禁 | 两实例共享计数准确的限流契约测试；超并发工具调用 429 用例 |

### Elevation of Privilege 提权

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-E1 |
| STRIDE | Elevation of Privilege |
| 场景 | scope 放大：身份解析或 actor 构造中 scope 收窄被绕过（如 is_super 留存导致 can() 跳过码清单）；机器令牌直执高危或调用批准接口 |
| 攻击者/前置条件 | 持 narrow scope 令牌的攻击者 |
| 受影响资产/边界 | 权限面 |
| #109 编号 | X1 |
| 3k 高危编号 | S1（HR4-a/M-06）、S2（HR4-b/M-07） |
| 现有防护 | 收窄后 is_super 强制落 false `server/plugin/sandadmin/src/Infra/Mcp/Biz/OrgActorSource.php:44-49`（头注明确写出原因）；双闸结构（MCP-INV-6）；高危永不直执（MCP-INV-4） |
| 缺口 | 现状缺口：生产机器令牌未实现，scope 语义只在 dev 面实例化；批准/拒绝接口未实现，「Bearer 直接 403」无从验证。规模化后新增缺口：无额外 |
| 归属 | 1.0 |
| 验证/门禁 | scope 外权限码调用 403 用例；is_super 账号 narrow scope 令牌不保留全量能力的测试；Bearer 批准 403 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-E2 |
| STRIDE | Elevation of Privilege |
| 场景 | 执行类工具命令注入：dev_run_phpunit 的 target 或参数拼接进 shell；未来业务写工具的参数注入到下游系统 |
| 攻击者/前置条件 | 持令牌的调用方 |
| 受影响资产/边界 | 内核执行面 |
| #109 编号 | 无直接对应（命令注入属输入校验面，#109 无对应条目） |
| 3k 高危编号 | 无直接对应 |
| 现有防护 | argv 固定前缀+白名单相对路径+proc_open 数组形式不过 shell，注入字符串一律 MCP_TARGET_REJECTED（`server/docs/mcp-dev.md:127-129`）；target 白名单 tests/ 下真实存在路径或映射回同路径的全限定类名 |
| 缺口 | 现状缺口：dev 面已收口；未来业务写工具参数校验依赖各工具 input schema（BusinessCatalog input 声明），schema 校验的强制执行点需在 x-mcp 生成落地时核实。规模化后新增缺口：无额外 |
| 归属 | 1.0（随 x-mcp 生成） |
| 验证/门禁 | 路径穿越/注入字符串拒绝用例；schema 外参数拒绝用例 |

| 字段 | 内容 |
| --- | --- |
| 威胁 ID | MCP-E3 |
| STRIDE | Elevation of Privilege |
| 场景 | 外部 MCP/SSRF：框架调外部 MCP 时被诱导访问内网地址/云元数据；或凭证明文落库落日志 |
| 攻击者/前置条件 | 控制外部 MCP 端点或能登记端点的人 |
| 受影响资产/边界 | 内网可达面、凭据资产 |
| #109 编号 | T3、X3、E1、T2 |
| 3k 高危编号 | 无直接对应（3k S8 出网 SSRF 为中危） |
| 现有防护 | 设计三道闸（`mcp.md` 第三节）：每工具白名单+返回体大小上限+每分钟调用预算；凭据经 N5 加密进密钥体系；出网走统一入口（地址校验、内网拦截、强制证书链与主机名校验；R61 禁 verify=false 覆盖 MCP 出网）。实现：全部**未实现**；统一出网客户端在 #117（**PR 未合并，不计入 main 已落地**） |
| 缺口 | 现状缺口：外部 MCP 客户端整条未实现——这不是漏洞而是能力缺位；风险在于 SandAI 等插件自行出网绕开统一入口（规范禁止但无静态门禁证据）。规模化后新增缺口：外部服务增多后调用预算与熔断（T2）成刚需 |
| 归属 | 1.0（统一出网客户端先行，U-4 随后） |
| 验证/门禁 | 内网地址/元数据地址拦截用例；重定向拒绝用例；凭据落库无明文检查；插件直连出网的静态门禁 |

## 八、现状缺口与规模化后新增缺口汇总

现状缺口（首期即存在）：

1. 生产机器令牌、持久幂等、待确认请求状态机与批准面、库表审计、
   OpenAPI x-mcp 构建期生成、外部 MCP 客户端——全部未实现
   （dev 面只是开发构建的最小骨架，生产 MCP 能力整体缺位）；
2. 限流为进程内计数，多 worker 等效放大；
3. 读类按权限码过滤与日志检索 SearchInterface 未实现；
4. 提示注入面只有结构性缓解，无终结方案（已按风险接受写明）。

规模化后新增缺口：

1. 多实例下共享限流计数、共享幂等存储成为硬前提；
2. 审计量增大后需要库表/列式/WORM sink（X2 接口已留）；
3. 外部服务与上游增多后调用预算、熔断、审批运营面成刚需。

均为「留了接口以后能补」：CredentialVerifier/RateLimiter/AuditSink
是端口接口（`server/docs/mcp-dev.md:142-144` 明确换实现不动内核）；
但生产 MCP 开放前，第 1 组缺口的持久化部分必须关闭——不属可接受
减法。
