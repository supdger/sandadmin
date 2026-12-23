# GPT Sol 独立终审：双层 MCP 四旗舰方案评审 + Fable 5.2 vs Opus 5.6 深度能力对比

- 模型：`gpt-6.2-sol / high`
- 退出码：0

---

# SandAdmin 1.x 双层 MCP 独立架构终审

**建议批准进入 P0。生产只读底座以 Opus 5.6 为主，采用 Astra 6.3 的数据库取消闭环和制品验收，采用 Fable 5.2 的蓝图确认交互和业务验收切片。Carbon 的门禁编号和插件挂起状态可以直接借用，门禁断言需要重写。** 融合稿可作为决策索引，进入任务拆解前须修正归因，并补齐撤权、审计和出站响应之间的时序。

## 第一部分 · 四份正式方案与融合稿终审

### 1. 综合排名

五项各 20 分，等权相加。评分依据是原文能否把设计写成可判定的行为，以及出现异常后系统能否保持安全。Astra 的仓库衔接依据是其自述核对的 2026-11-20 本地快照，当前宿主实现与实际运行表现仍待 P0 验证。 [四份方案与运行配置](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1) [Astra 的仓库核对范围](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3981)

| 排名 | 方案 | 架构严谨度 | 安全防呆 | 双库与 Workerman | 产品克制与落地 | 门禁与验收 | 总分 |
|---:|---|---:|---:|---:|---:|---:|---:|
| 1 | **Claude Opus 5.6** | 19 | 19 | 17 | 19 | 17 | **91** |
| 2 | **GPT 6.3 Astra** | 19 | 17 | 19 | 16 | 19 | **90** |
| 3 | **Claude Fable 5.2** | 18 | 15 | 15 | 18 | 17 | **83** |
| 4 | **Gemini 4 Carbon** | 17 | 12 | 14 | 15 | 16 | **74** |

- **Opus** 的最高价值是把风险变成默认拒绝、制品正控、固定统计和数据库权限约束。它以一分领先，主要来自首期选择更少、边界更硬。**Astra** 在三版本实测设计、同步驱动取消、容量预算和实际签名包验收上胜出，双协议和多进程分工则增加了首期工作量。 [Opus §0.2、§1.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1450) [Astra §5.3–5.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6497) [Astra §7.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7226)
- **Fable** 的确认台、二次演进和逐步业务剧本适合直接拆任务，撤权与恢复机制拉低总分。**Carbon** 擅长把要求写成 CI 检查项，但若干项检查的是配置、表面症状或理想时延，覆盖不到它声称封住的失效路径。 [Fable §2.7、§7.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:526) [Carbon §7.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3867)

### 2. 逐案挑刺

#### Claude Fable 5.2

1. **撤权以主库提交为准，实际执行却优先信共享缓存。** §4.2 在事务提交后刷新共享缓存，入口优先从缓存读版本，返回前复核也未指定必须直读主库。刷新延迟或失败时，前后两次都可能读到旧版本。原文同时写“下一个请求即生效”和“提交后 1 秒外无旧放行”，两者会产生不同验收结果。 [Fable §4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:821)
2. **正向落盘管得严，回滚缺少同等保护。** §2.2 的 `blueprint.rollback` 只接收 `apply_id`，§2.6 还建议 AI 调用它。条款未要求核对落盘后新增的人工修改，也未为回滚绑定新的人工确认。§2.3 的模块锁与逐文件验哈希无法处理多文件写到一半进程退出，也管不到不同模块共享的注册表和迁移命名空间。 [Fable §2.2–2.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:415) [Fable §2.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:508)
3. **允许敏感指标灵活切片，披露控制却以单次查询为主。** §3.7 允许低基数筛选、可变时间范围和最多两跳关联。§4.3 虽有次级抑制、禁极值和频控，门槛仍按记录数计算，频控也以单主体为主。同一人多张工单、关联放大，以及多个报表和范围重叠，都可能让单次检查通过而组合结果失守。 [Fable §3.7](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:665) [Fable §4.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:846)
4. **把可执行 `down` 当作 MySQL 非事务迁移的主要补救。** §2.5 要求每个迁移有 `down`，§2.6 验的是结构回环。MySQL DDL 已生效、台账还未写入时进程退出，下一次执行仍需识别真实结构和已完成步骤。删列再重建也无法恢复原值。生产需要逐步记账、结构复核和前向恢复。 [Fable §2.5–2.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:483) [MySQL 8.4 隐式提交](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)

#### Claude Opus 5.6

1. **二次验权的位置留出了出数竞态。** §4.1 的顺序是再验版本、字段处理、写完成审计、返回。撤权可能在同步审计阻塞期间提交，此时响应尚未交付。§4.2 已区分复核前撤权与已开始发送，仍需定义中间这段的行为，并让测试能确定复现该时序。 [Opus §4.1–4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2064)
2. **固定统计规则无法推出它自己的验收答案。** §4.5 规定小组与其他小组合并。§7.5 的“其他”只有 3 条，“网络”有 12 条，已经达到门槛，剧本却要求两组并成 15 条、均值 180.00。算术正确，合并资格缺失。实现者必须补定何时抑制一个已达标组、何时隐藏整份结果，以及如何处理跨报表、范围变动和月末纠错。 [Opus §4.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2124) [Opus §7.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2543)
3. **独立看门狗能回收 Worker，数据库终止还缺实现闭环。** §5.3 正确识别了阻塞 PDO 会卡住本进程定时器。它提出终止超时 Worker，§7.3 又要求数据库端查询在时限内消失，中间缺少独立取消、确认实际退出、淘汰状态不明连接的协议。这会使应用已经释放进程名额时，数据库仍承担旧查询。 [Opus §5.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2332) [Opus P1-10](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2523) [MySQL 8.4 取消语义](https://dev.mysql.com/doc/refman/8.4/en/kill.html)
4. **插件“文案修正”自动沿用发布，绕过了对实际模型输入的复审。** §6.3 允许文案修正自动沿用并记录新哈希。工具描述、Prompt 和资源文本会改变客户端行为，验签能证明来源，既有发布审批只覆盖当时审过的内容。兼容升级应继续提供已审版本，外部文案变更须进入复核。这里 Fable §6.2 的冻结旧文案更稳。 [Opus §6.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2453) [Fable §6.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1240)

#### Gemini 4 Carbon

1. **视角模拟器会把目标身份的数据直接给操作者。** §3.3 可选任意真实非超管账号，按该账号的范围查真实库，再原样展示 JSON-RPC。模拟器还展示被过滤的行数和隐藏列名称。只读事务保护写入，无法保护读出边界。模拟必须在查询和聚合前取目标身份与操作者的权限交集，诊断信息也要裁剪。 [Carbon §3.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3256)
2. **撤权只覆盖下一次入口检查，原文却承诺零窗口。** §4.2 与 §6.3 只规定 Worker 在下一请求核版本，§3.1 允许 POST 产生 SSE。“旧令牌存活 0 ms”的门禁没有约束正在取数或已经开始出帧的请求。多 Worker 下应分别验证新请求、在途未交付请求和已经交付的响应。 [Carbon §3.1](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3196) [Carbon §4.2、§6.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3393) [Carbon 下线条款](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3838)
3. **整日窗口和 `COUNT(*) ≥ 5` 只覆盖最简单的小桶。** §4.3.2 允许整日、整周、整月的重叠范围，按行计样本，小桶仍返回精确计数。§7.3 还要求同一批数据既返回上层精确汇总，又返回下层小桶状态，缺少互补抑制。原门禁通过，敏感披露仍可能失败。 [Carbon §4.3.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3418) [Carbon §7.3 幕五](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3918)
4. **异步批落库承诺了审计完整率，出数前没有持久确认。** §1.2 把审计交给异步任务，§4.6 强调权限和逐行哈希链，却没规定入队何时算持久、队列满时是否拒答、多 Worker 如何维护链头。进程在响应后、批落库前退出时，已经披露的数据可能没有记录。 [Carbon §1.2.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2724) [Carbon §4.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3460)

#### GPT 6.3 Astra

1. **超管 OAuth 留下了不同于机器令牌的身份语义。** §4.1 禁止超管作为长期服务账号，却允许其本人使用 OAuth，§7.4 又只要求超管无法绕过发布与字段策略。原文没有证明宿主 RBAC 和数据范围在超管身份下仍会显式、有限地求值。首期在签发、换发和执行三处统一拒绝超管主体，使用有独立授权的普通业务账号。 [Astra §4.1](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:5921) [Astra PROD-07](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7255)
2. **隐私原则写得比可执行契约完整。** §4.4 要按受保护主体去重，执行互补抑制和跨请求保护，§1.4.2 示例却只给平均值、字段和 `min_group_size`，少了保护主体、贡献单位和获准形状。§7.6 对差分只验“阻止或限制”，限频也可能被判通过。审批依据、运行规则和通过判据必须用同一套指标契约。 [Astra §1.4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:4298) [Astra §4.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6047) [Astra 场景九](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7587)
3. **确认在文件写入以后才消费，留下崩溃后的执行歧义。** §2.5 规定先写文件，再原子消费确认；同节也承认多文件替换无法整体原子。进程在这两步之间退出，原确认与真实工作区可能分别处于旧、新状态。文件变更日志是可用基础，还须在首次改动前持久化取得单次执行权，恢复时以同一计划核对执行结果。 [Astra §2.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:4685)
4. **P0 出口引用了 P1 才正式交付的能力。** §7.2 要求确定性生成和三版本迁移回环，§7.3 才安排完整生成器及迁移生成。P0 用标杆的最小纵向原型即可证明可行性，原文没写清这个边界。双协议、请求关联 SSE、分角色 Worker 也列入首期设计，8 周只能在 P0 跑出 SDK、驱动和制品基线后重新估算。 [Astra §7.2–7.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7113) [Astra §3.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:5044)

### 3. 对融合稿五项裁定的复核

| 融合裁定 | 终审意见 |
|---|---|
| **① 生产允许清单 + 制品扫描** | **采纳，修正归因。** Fable §1.5 和 Astra §1.5 都明确写了允许清单，Carbon 才以指定路径剔除为主。采用 Opus B4 的扫描正控和 B10 的签名绑定，加上 Astra ISO-11 的安装插件后复验。文件漏装由正常功能冷启动和业务冒烟兜住。 [融合稿 §三.1](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:40) [Fable §1.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:142) [Opus §1.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1545) [Astra §1.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:4415) |
| **② P1 无会话、无 SSE** | **采纳，补齐版本行为。** 这会减小会话、连接和出站时序的复杂度。连接、队列和共享 DB 仍需独立限额。P0 锁定真实客户端支持的修订版。`2025-11-25` 的请求可用 JSON、GET 可回 405、已接受的通知回 202 空体。若选择 `2026-07-28`，按其逐请求元数据规则验收。首期关闭变更订阅，客户端目录过期时调用仍须重验。 [融合稿 §三.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:42) [MCP 2025-11-25 传输规范](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports) [MCP 2026-07-28 传输规范](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http) |
| **③ 固定统计形状，少量自由聚合例外** | **采纳前半，删除首期敏感指标自由切片例外。** 固定形状是准入条件，还须用 Astra 的去重保护主体和互补抑制，审查可同时访问的报表、合计、时窗和发布版本。`k ≥ 5` 与整日边界无法单独放行。证据不足时隐藏指标。 [融合稿 §三.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:44) [Opus §4.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2124) [Astra §4.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6047) |
| **④ 审计失败拒答，183 天下限、200 天默认** | **采纳，补持久确认和证据语义。** Fable 也要求先落审计再出数，Astra 允许先可靠持久再异步归档。Opus 的增量是开始与完成事件、缺尾告警和账号拆分。Carbon 原文授予 `INSERT, SELECT`，融合稿的“只写”归因有误。200 天是默认值，若六个自然月也是适用要求，按两种期限中较晚者清理，并支持保全冻结。 [融合稿 §三.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:46) [Fable §4.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:909) [Opus §4.3、§4.8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2098) [Astra §4.8.3–4.8.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6342) |
| **⑤ 聚合缓存关闭，机器令牌先于 OAuth** | **采纳，明确首发口径。** P1 初始关闭业务结果缓存。机器令牌先完成只读试点，OAuth 预登记和目标客户端互通仍是本轮 P1 正式首发门禁。P0 核实成熟授权服务器、资源受众、精确回调和撤销链。若目标客户端无法配置预登记资料，在 P0 解决客户端选择及授权适配。 [融合稿 §三.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:48) [Opus §3.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1849) [MCP 授权与客户端预登记](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization) |

融合稿另有三处会直接影响施工。**固定筛选并非 Astra 独有**，Opus 已规定默认固定，Carbon 也规定服务端强制合并，Astra 的增量是明确 `AND` 语义和越权负例。**“五元组”和“原子回滚”不宜照抄**，前者丢掉了 Fable 的真实库基线和完整写入计划，后者超出了 Astra 对逐文件替换和冲突恢复的承诺。**“全套 Carbon 门禁”会漏验 PG 15**，其演进和鉴权矩阵实际列的是 PG 17 与 MySQL。Astra 明确把大规模异步分析列为后续，融合稿也应修正这项 P1 归因。 [融合稿 §二、§四](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/assistant_synthesis.md:24) [Opus §3.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1890) [Carbon §3.2、§7.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3242) [Carbon 门禁矩阵](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:3870) [Astra §7.9 延后项](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7816)

### 4. 可拍板的 P0 硬红线

以下七项同时补齐四份方案尚未闭合的工程边界。**P0 先做设备报修最小纵向切片**，用一份契约贯穿本地人工确认、生成、签名制品、真实客户端查一项业务能力，以及撤权、取消和审计故障。完整开发工具集、正式管理台与生产只读产品在 P1 交付。这个划分采用了 Astra 的 P0 风险验证思路，保留 Fable 和 Opus 对开发闭环的交付要求。 [Opus §8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2617) [Fable §7.1–7.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1281) [Astra §7.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7113)

1. **契约与制品。** 冻结字段稳定 ID、字段保护偏序、查询与指标语义、权限码及静态注册规则。OpenAPI 与插件清单映射同一权威定义。生产允许清单涵盖前后端依赖闭包，门禁绑定最终签名包，安装插件后复验。宿主按 1.x 单租户和现有插件信任模型工作，P1 生产注册器只生成读能力。 [Opus §1.4–1.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1545) [Astra §6.3、§6.7](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6883) [Astra 插件信任边界](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7055)
2. **确认与恢复。** 开发工具首选 stdio，人工确认台独立回环。确认绑定人、工作区、完整计划、依赖锁、真实迁移基线和输出摘要。首次写入前登记单次执行状态，逐文件恢复遇新的人工作业即停止覆盖。适配共享生成文件和迁移命名空间的锁。三版本测试只连已授权、预置的隔离库，生产纠错采用前向修复。 [Fable §2.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:422) [Opus §2.3–2.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1726)
3. **撤权与数据快照。** 权限、发布和插件状态从权威主库的新鲜快照读取，派生缓存须基于同一个版本。把最终放行定义在**完整脱敏响应交给传输层**的明确承诺点，与撤权提交建立可验证的先后顺序。P0 要覆盖审计阻塞期间撤权、角色或部门树变更、跨实例主库切换。业务行的部门归属、所有者或软删也会改变可见性，保护数据首期走权威只读查询。副本或冻结报表须证明业务事实与授权处于同一安全水位后再启用。 [Opus §4.1–4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2051) [Fable §5.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1153) [Astra §5.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6678)
4. **统一外放边界。** 明细、聚合、列表、Resources、Prompts、模拟和错误提示共用授权决策。固定筛选由服务端强制相交。模拟先取目标与操作者的行列交集再查询，发布绑定本次通过模拟的修订。敏感统计只接受审过的固定形状，必须定义保护主体、贡献上限、互补抑制和版本更新规则。隐藏字段也要从诊断和替代工具提示中裁掉。 [Opus §3.3–3.5、§4.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1868) [Opus 固定统计](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2124)
5. **三版本数据库真实终止。** 用生产拟用的同步驱动，在 PG 15、PG 17、MySQL 8.4 上验证只读权限、存量升级、查询口径和取消。独立 Worker 池、有界队列、多级配额原子预占、扫描成本和响应字节各有上限。将融合稿的 **3,000 ms 作为 P0 慢查询实验目标**，分别记录拒绝入场、响应截止、数据库实际终止和连接恢复。共享 CPU、主库、代理与审计容量用正常负载和满载两组数据核验，P0 据实冻结 SLO。 [Astra §5.3–5.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6497) [Workerman 阻塞与协程说明](https://manual.workerman.net/doc/en/coroutine/coroutine.html) [MySQL 8.4 执行时间提示](https://dev.mysql.com/doc/refman/8.4/en/optimizer-hints.html#optimizer-hints-execution-time)
6. **审计与分区恢复。** 出数前获得持久审计回执，区分开始、拒绝、结果已准备及交付状态未知。应用写入身份只追加，审计查询与分区维护分角色。验收覆盖审计故障、磁盘或队列满、月界、迟到事件、兜底分区已有数据及恢复后对账。完整性检查点放在独立保护域。PG 默认分区已有落入新分区范围的数据时，直接挂新分区会失败，这条须进真实演练。 [Opus §4.8–4.10](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2168) [Astra §4.8.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6342) [PostgreSQL 15 分区挂载规则](https://www.postgresql.org/docs/15/sql-altertable.html)
7. **插件生效版本及首发门禁。** 授权快照绑定签名包、契约、处理器与兼容的数据库结构版本。滚动发布中新旧 Worker 混跑时，只有与权威状态匹配的版本可执行。先提交逻辑下线，再排空或取消在途查询，之后才清理文件或迁移插件库。重新启用需显式恢复发布。至少两个目标客户端验证协议和鉴权，三版本在同一签名候选上完成标杆回归。P2 仅冻结档位与安全约束，正式流转不得标为草稿，高危申请人不得自批。 [Opus §6.2–6.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2439) [Astra §6.6、§7.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7015) [Astra 生产验收门禁](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7245)

## 第二部分 · Fable 5.2 与 Opus 5.6 专项对比

### 1. 五维正面交锋

| 维度 | Fable 5.2 | Opus 5.6 | 本题判定 |
|---|---|---|---|
| **架构抽象与边界** | §1.2 将契约、编译器、生成器、网关与管理端分包，依赖方向一目了然。 | §1.2–1.4 用更少的运行边界说明两端如何独立启动、组装和验证。 | **Fable 更适合定义模块职责，Opus 更适合定制品边界。** |
| **安全与二阶失效** | §4.3 想到次级抑制，§6.2 冻结已审阅文案，考虑了策略之外的模型输入。§4.2 对缓存刷新过于乐观。 | §4.2–4.8 同时考虑部门树变化、双查权威、互补统计、配额预占和审计缺尾。 | **Opus 更强。** Fable 的文案冻结值得反向吸收。 |
| **双库与 Workerman** | §2.5 有详细类型映射。§5.2 要求显式传递上下文并测试异常后串权。 | §2.5 区分 MySQL 隐式提交与 PG 并发建索引。§5.3 识别同步 PDO 会卡定时器，并给出连接总量公式。 | **Opus 更接近生产故障模型。** 数据库实际取消仍由 Astra 补齐。 |
| **产品克制与任务拆解** | §2.7 只审不改、失效置灰、驳回再预览。§7.2 和 §8.3 适合直接据此拆分用户路径和老板决策。 | §3.1 砍掉首期 SSE，§7.1 把权限与真实协议验证置于排期之前。 | **Fable 更会设计使用流程，Opus 更会压住首期工程变量。** |
| **契约质量与可审查性** | §1.7 的完整样例和能力目录投影便于开发者追踪一处变更如何影响两端。 | §1.5 有稳定 `fid`、删除墓碑、注册表标识和未知属性拒绝。§4.4 明确掩码与仅聚合互不包含。 | **Opus 的演进规则更精确，Fable 的解释和示例更适合交接。** |

[Fable §1–8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:10) [Opus §1–8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1425)

### 2. 六个具体分水岭

1. **都做生产白名单，Opus 追问门禁会不会失灵。** Fable 的 BG-06 用调试环境变量反查开发入口，BG-09 复编能力目录并比对。Opus 的 B4 让同一扫描器必须在开发构建上检出标记，B10 把门禁报告绑定最终签名制品。Fable 能证明一组检查跑过，Opus 进一步验证检查器能报错、结果对应哪份包。 [Fable §1.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:155) [Opus §1.4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1545)
2. **都有人点确认，Fable 更接近“所见即所得”，Opus 更重视断电恢复。** Fable 把目标库结构、迁移基线、选项和计划产出纳入指纹，复核后写入已展示的计划。Opus 多了依赖锁和标准化规则，暂存校验、恢复日志和逐写入点中断都有验收。可落地的组合是用 Fable 的输入覆盖与确认交互，配 Opus 的执行恢复。 [Fable §2.3、§2.7](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:422) [Opus §2.3、P0-8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1726) [Opus P0 门禁](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2497)
3. **都想到返回前撤权，Opus 选对了权威来源。** Fable 的前后复核可能继承同一份陈旧缓存。Opus 明确从主库读，并单列角色、部门树的 `rbac_epoch`，覆盖改一处组织规则影响一批用户的情形。Opus 更适合定撤权模型，终审仍须把末次复核推进到明确的响应承诺点。 [Fable §4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:821) [Opus §4.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2071)
4. **都知道小桶有风险，Opus 敢于减少可查询的组合。** Fable 保留低基数筛选及滚动时间窗口，再用次级抑制、禁极值和频控降低风险。Opus 对仅聚合字段固定指标、维度和已结束月份，并提出发布前枚举组合。Opus 应定敏感统计的产品边界，Fable 更适合设计公开和低敏统计的交互。Opus 自带合并桶反例，说明其规则仍须经过固定数据集逐项审查。 [Fable §4.3](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:846) [Opus §4.5、§7.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2124) [Opus 合并桶验收](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2576)
5. **都拒绝无审计出数，Opus 更能处理故障后的不确定状态。** Fable 一次完成审计简单直接，但按请求到达时间封“上一分钟”，跨分钟才落库的请求可能成为迟到事件。Opus 在查询前、返回前分别留事件，能区分完整记录与缺尾，并独立分配审计读写权限。最终应保留这份可对账性，封存按持久化顺序或明确的迟到处理推进。 [Fable §4.6](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:909) [Opus §4.8](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2168)
6. **都选 Streamable HTTP，Opus 的首期协议边界更完整。** Fable 保留可选进度流，并宣布列表变化通知，未写清无会话时通知如何交付。Opus 把 JSON、无 Session ID、GET 405 和 `listChanged=false` 一起规定。这个决定可直接进入 P0 互通验证，剩余工作是锁定版本行为和目标客户端。 [Fable §3.1](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:561) [Opus §3.1](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1834)

### 3. 后续选型与分工

- **优先派 Fable 5.2 写用户路径和交付切片。** 适合蓝图确认台、插件开发首用及二次演进、列表创建草案、发布与升级提示、按角色拆解设备报修验收。要求它交付用户动作、状态变化、失败反馈和拒绝条件。它本轮对确认台和业务剧本的展开，能直接帮助实现者还原真实使用过程。 [Fable §2.7、§7.5](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:526) [Fable 标杆剧本](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1339)
- **优先派 Opus 5.6 定安全契约或做独立复审。** 适合发行隔离、插件权限变更、字段政策、统计披露、撤权、审计故障和高危审批。要求它交付不变量、失败时序和可执行负例。涉及数据库真实取消、容量和现有宿主适配，交给工程验证，以三版本运行证据裁决。 [Opus §4](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:2049) [Astra §5.4、§7.2](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:6551)
- **值得组合，用在高风险交付上最划算。** 让 Fable 先写实际工作流和业务验收，Opus 针对固定候选独立找越权、崩溃和并发反例。若是先冻结权限或插件生命周期契约，可让 Opus 首写，再由 Fable 检查管理员能否理解和完成操作。以上判断限于本次成品。两份 Claude 在包头均标为 medium，Astra 方案则记录了 high 和三项子任务，单题成品比较不足以推断通用模型排名或成本优势。 [汇总包头](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:1) [Astra 原方案模型记录](/Users/supdger/agent-work/assistant/58-sol-review-4flagship-mcp-plans-1222/all_4_plans.md:7908)

**本轮状态**　已完成只读文档终审及相关标准核对。未修改方案、未构建或实跑数据库及客户端、未提交、未部署、未做线上验证。任务资源登记被只读沙箱阻止，提权请求未能建立，评审继续以只读方式完成。

**模型记录**　主 Agent 为 `gpt-6.2-sol / high / openai`，根任务请求配置未单独记录。子任务 `fable_opus_review`、`carbon_astra_review`、`synthesis_review` 均请求继承主 Agent，各自实际记录均为 `gpt-6.2-sol / high / openai`。

=== RUN COMPLETE ===
=== RUN COMPLETE ===
