# SandAI 内置核心运行层契约

本文是 SandAI 1.x 内置能力的运行层、扩展接口与存储契约。SandAI 是 SandAdmin 1.x 内核能力，源码在 `server/plugin/sandadmin/src/{Domain,Infra,Module}/Ai/`；表结构以 `server/plugin/sandadmin/database/migrations/` 中 0015–0040 迁移（PostgreSQL 与 MySQL 双库同名配对、各带 `.down.sql`）为准，改动表结构必须另出后续迁移并同步更新本文。

## 1. 运行顺序

`Sandadmin\Module\Ai\AiRuntime` 是统一入口，每次调用按固定顺序执行：

1. 读组织配置；组织不存在或停用时直接拒绝。
2. 渲染版本化提示词模板；变量集合必须完全一致，模板分隔符与控制字符禁止进入变量值。
3. 用确定性 Token 估算器裁剪上下文；系统指令完整保留，普通轮次从新到旧装入，只有最新轮次过大时才截尾。
4. 用输入估算 Token 与输出预留上限计算最高候选成本，并在共享配额账本中创建 lease。
5. 按场景候选链调用供应商；候选显式声明哪些失败类型可以回退。
6. 成功后用供应商返回用量结算 lease，但结算额最高只能等于预留额；失败则释放 lease。
7. 成功与失败的供应商尝试都写计量记录；请求 scoped 键在 `finally` 中清除。

Token 估算器只用于预算收口，不是任何供应商的计费分词器。供应商成功结果必须带非零 Token 用量，漏报按响应契约错误处理；配额账本为了守住月度硬上限，最多只结算本次 lease 已预留的 Token 与成本，计量表仍记录供应商返回的原始用量。组织配置声明唯一成本币种，路由估算币种不一致时 fail-closed，避免不同币种混入同一月度成本账本。

## 2. 供应商适配契约

`AiProviderInterface` 是 OpenAI 兼容、Anthropic、Gemini、本地模型共同遵守的唯一端口。适配器可以有不同的 wire 编解码，但对内核必须满足同一契约：

- `profile()` 返回静态描述：供应商名、类型、模型、端点、支持操作、输入/输出费率、币种、密钥引用。
- `invoke()` 接收统一 `AiInvocation`，返回统一 `AiResult`；对话、补全、结构化输出不得分裂成三套业务接口。
- 适配器必须在传输层执行 `timeoutMs`，超时归为 `AiProviderException::TIMEOUT`；不得在适配器内隐藏重试，重试与回退只能由路由候选链决定。
- DNS、IP、协议与端口出站校验必须使用宿主出站安全闸门；远端供应商必须 HTTPS，本地模型只允许按部署白名单走 HTTP/HTTPS。
- 密钥只通过 `credentialRef` 经 `AiCredentials` 读取；密钥不得进入日志、异常、审计、计量记录或模型消息。
- 网络错误、限流、上游 5xx、响应形状错误分别归为 `TRANSPORT`、`RATE_LIMITED`、`PROVIDER`、`CONTRACT`；异常消息不得携带完整上游响应原文。
- 结构化输出必须返回数组数据；声明了 `outputSchema` 时，路由层还会再做一次 Schema 校验，不能把安全责任只放在供应商侧。
- 成功结果必须带非零 Token 用量；缺用量即 `CONTRACT`，不允许零成本穿透。币种必须与登记币种一致。
- 结果中的 `provider` 与 `model` 必须等于登记值，防止代理 silently 换模型。

各类供应商的映射口径：

| 类型 | wire 映射 | 统一归一化 |
| --- | --- | --- |
| OpenAI 兼容 | chat/completion/structured 按目标服务支持的响应式或聊天补全接口编码 | `messages`、`maxOutputTokens`、JSON Schema、usage 归一到统一对象 |
| Anthropic | system 消息从消息列表分离后进入 system 字段，普通轮次进入 messages | content block、stop reason、usage 归一；不支持的操作返回 `UNSUPPORTED` |
| Gemini | system instruction 与 contents 分开编码 | candidate content、finish reason、usage metadata 归一 |
| 本地模型 | 默认按 OpenAI 兼容形状编码 | 端点必须过出站闸门；本地失败不得绕过回退策略 |

## 3. 上下文预算口径

`AiTokenCounter` 使用稳定近似值：非 ASCII 字符计 1 Token，ASCII 每 4 字符计 1 Token，每条消息另计 4 Token 结构开销。该算法故意简单、无外部依赖、跨进程确定。

`AiBudget(totalContextTokens, reserveOutputTokens)` 中输入可用量为 `total - reserve`。组织配置同时给出总上下文与输出预留；运行层还会把单次 `maxOutputTokens` 压到组织输出预留以内。

裁剪结果必须满足：

- 系统指令永不被截断；系统指令自身超预算即失败。
- 普通轮次按从新到旧选择，丢弃 oldest-first，保证同一输入恒得同一输出。
- 若最新轮次自身过大，只保留其尾部，因为尾部通常最接近当前问题。
- 不向模型或静默日志暴露被裁剪内容的秘密；裁剪只返回计数。

## 4. 工具安全闸门口径

`AiToolSandbox` 对模型传入的工具名与参数永远按不可信输入处理，顺序固定为：

1. 工具白名单。
2. 调用通道策略（`AiToolPolicy`）：Agent 工具白名单与读写分级上限，只收窄不放宽。
3. 工具组织白名单与操作人组织归属。
4. 操作人权限点。
5. 输入 JSON Schema 子集。
6. 高危工具一次性确认令牌。
7. 执行 handler。
8. 输出 Schema、脱敏（通用密钥词表 + 工具登记的 `redactFields`）、审计摘要。

Schema 子集只支持 object/array/string/integer/number/boolean、`properties`、`required`、`additionalProperties`、`items`、长度与数值范围、`enum`。根对象必须关闭额外属性；不支持引用、pattern、anyOf 或动态关键字。

高危确认令牌是 HMAC 签名的一次性令牌，绑定组织、操作人、工具名和规范化参数摘要。审计只记录脱敏后参数摘要与结果摘要，不记录原始秘密。

## 5. 表与迁移对照

宿主迁移门禁要求「一份迁移只做一个结构单元」：每张表一份迁移，每个索引另一份迁移。DDL 以迁移文件为准，本节只列对照。

| 表 | 建表迁移 | 索引迁移 | 说明 |
| --- | --- | --- | --- |
| `sand_ai_usage` | 0015 | 0016、0017 | 供应商调用计量，雪花主键 |
| `sand_ai_tool_audit` | 0018 | 0019、0020 | 工具闸门审计，只存脱敏后摘要 |
| `sand_ai_confirmation` | 0021 | 0022 | 高危工具一次性确认令牌核销 |
| `sand_ai_org_config` | 0023 | — | 组织开关、上下文预算、月度配额 |
| `sand_ai_quota` | 0024 | — | 组织月度已结算用量，配额桶锁点 |
| `sand_ai_quota_lease` | 0025 | 0026、0027 | 配额预留租约 |
| `sand_ai_provider` | 0028 | 0029 | 模型供应商，API Key 信封加密 |
| `sand_ai_conversation` | 0030 | 0031 | 会话，`agent_key` 绑定领域 Agent |
| `sand_ai_message` | 0032 | 0033、0034 | 消息与用量，`citations_json` 存引用来源 |
| `sand_ai_knowledge_collection` | 0035 | 0036 | 知识库集合，按组织 + 作用域隔离 |
| `sand_ai_knowledge_document` | 0037 | 0038 | 知识库文档，`source_key` 业务稳定来源键 |
| `sand_ai_knowledge_chunk` | 0039 | 0040 | 内置 database 引擎切片 |

两库差异只在方言：时间 `timestamptz(0)` / `datetime(0)`，JSON `jsonb` / `json`，正则约束 `~` / `REGEXP`，MySQL 表统一 `utf8mb4_0900_bin`。

## 6. 配额并发不变量

- `sand_ai_quota` 的组织+月行是同一配额桶的串行锁点；reserve/settle/release 都先锁它。
- 未过期 lease 的合计加已结算用量不得超过组织配额；限额为 0 表示该维度不限量；单笔 settle 不得超过该 lease 的预留额。
- lease 过期后不再挡住新预留，避免进程崩溃把组织永久锁死；正在执行的调用完成时仍可 settle，因为成本已经发生。
- `sand_ai_confirmation` 用单行 DELETE 的影响行数原子核销，双库语义一致。
- `sand_ai_usage` 与 `sand_ai_tool_audit` 是持续增长表，主键由应用层雪花发号器写入，接口输出时必须转字符串。

## 7. 明确不做的事

- 本文不授权执行生产建库或迁移。
- 核心运行层（0015–0027）本身不新增 HTTP 管理接口；真实供应商、会话与 SSE（0028–0034）见第 8 节，扩展接口与知识库（0035–0040）见第 9、10 节。
- 工具审计不是业务审计日志的替代品；需要进入统一审计检索时，由上层把 `AiToolEvent` 再映射到审计 sink。

## 8. 真实供应商、会话与 SSE 配置口径

SandAI 后台配置入口使用 `/api/admin/v1/ai/providers` 与 `/api/admin/v1/ai/conversations`。`driver=openai` 覆盖 OpenAI 兼容接口（含 DeepSeek、OpenRouter），`driver=anthropic` 使用 Anthropic Messages API。`endpoint` 可以填供应商根地址或带 `/v1` 的地址，系统统一补全到 `/v1/models`、`/v1/chat/completions` 或 `/v1/messages`。

API Key 只以宿主 `SAND_CRYPTO_KEY` 信封加密密文落入 `sand_ai_provider.key_ciphertext`，并绑定组织号；接口只返回 `has_key` 与 `key_last4`。密钥不进入日志、审计、异常、SSE 帧或工具结果。更换密钥时在编辑请求中重新提交 `api_key`；不提交该字段则保留原密文，但改动上游 origin（协议、主机或端口）时必须同时重新提交密钥，避免旧密钥被送到新地址。

出站地址先过 SSRF 闸门：远端供应商必须 HTTPS；只有部署白名单内的本地模型地址可以 HTTP/HTTPS。禁止环回、私网、链路本地、组播、保留与云元数据地址；连接时钉住已解析 IP，TLS 仍按原主机名校验证书。测试连接返回真实延迟与中文原因，不把上游响应原文或密钥回显给前端。

会话与消息落 `sand_ai_conversation`、`sand_ai_message`，雪花编号在接口统一输出字符串；所有读改同时带 `org_id` 与操作人 `actor_id`。当前宿主仍是单组织部署，后台入口使用 `SingleOrgContext::DEFAULT_ORG_ID`；仓储与服务已经按组织字段隔离，未来多组织身份落地时不得放宽这层查询。SSE 对话帧为 `delta`、`tool_start`、`tool_result`、`citation`、`a2ui`、`error`、`done`；`citation` 携带本轮新增的知识库引用来源，`done` 汇总整轮 `citations` 并带 `agent_key`。上游限流、超时、断连或客户端提前断开时都走同一个关流回调：撤销 tick 定时器、关闭上游 socket，再落库助手消息。A2UI 只放行 v1.0 官方信封与 Card/Column/Row/List/Text/Divider/Button 白名单子集，未知组件、未知字段、内联危险文本和危险协议一律拒绝。

内置只读工具为 `system_health`、`audit_log_summary`、`task_queue_status`、`org_role_stats`、`knowledge_search`。每次调用仍走 `AiToolSandbox`：组织归属、真实权限码、输入输出 Schema、脱敏与审计一项不绕过。对应权限码分别是 `ai:health:index`、`ai:audit:index`、`ai:task:index`、`ai:org:index`、`ai:knowledge:search`。

## 9. 插件扩展：工具与 Agent 注册中心

业务插件（例如律序）实现 `Sandadmin\Domain\Ai\AiExtension`，在自己的 Webman 插件配置里声明：

```php
// server/plugin/lvxu/config/ai.php
return ['extensions' => [static fn () => new \Lvxu\Ai\LvxuAiExtension()]];
```

每项是 `AiExtension` 实例或返回实例的无参闭包，不接受类名字符串（避免按字符串动态实例化）。`AiExtensionCatalog` 收集 `config('plugin.<插件>.ai.extensions')` 与 `config('plugin.<vendor>.<插件>.ai.extensions')`，由容器按进程持有；每次装配 AI 模块按「宿主内置 → database 引擎 → 插件扩展」顺序登记。

`register(AiExtensionRegistrar $r)` 内可登记：

- `$r->tool(AiToolSpec)`：工具名必须以 `<插件标识>_` 开头、`owner` 等于插件标识、权限码域等于插件标识；`tier` 为 `read` / `write` / `high_risk`；`redactFields` 列出额外脱敏字段，审计摘要与回显都先脱敏再计算。
- `$r->agent(AiAgentSpec)`：`key` 形如 `<插件标识>.<名称>`；系统提示词、工具白名单（只能引用宿主内置工具或本插件工具）、读写分级上限（默认 `read`，可放到 `write`，禁止 `high_risk`）、默认模型（覆盖供应商登记模型）、输出 Token 上限、知识库作用域白名单、使用权限码（域等于插件标识）。
- `$r->knowledgeProvider(AiKnowledgeProvider)`：登记新的检索引擎（如向量引擎），引擎标识全局唯一。

登记是整批校验：任一项冲突（重名、越权引用其他插件工具、工具分级超过 Agent 上限）整个插件都不生效并记日志，不影响宿主与其他插件。调用链上 Agent 再收窄一层：流式对话把 Agent 的工具白名单与分级上限作为 `AiToolPolicy` 传进沙箱（拒绝码 `AI_TOOL_NOT_ALLOWED`、`AI_TOOL_TIER_FORBIDDEN`），交给模型的工具清单还会按操作人权限裁剪；高危写工具永远不会被流式对话自动执行。

后台接口：`GET /api/admin/v1/ai/agents` 列出当前操作人可用的 Agent；新建会话时可传 `agent_key`（缺省 `sandadmin.assistant`），会话与消息接口都回带 `agent_key`。

## 10. 知识库 / 检索接口契约

领域对象都在 `Sandadmin\Domain\Ai`：

| 类型 | 作用 |
| --- | --- |
| `AiKnowledgeCollection` | 集合：组织 + 业务作用域（如 `lvxu:statute`）+ 集合名 + 引擎标识 + 启停 |
| `AiKnowledgeDocument` | 待入库文档：`source_key`（同集合唯一）、标题、正文、来源地址、标量元数据 |
| `AiKnowledgeQuery` | 检索请求：组织、作用域列表（必填）、检索词、条数（≤20）、元数据等值过滤、可选集合编号 |
| `AiKnowledgeHit` | 命中：集合/文档/切片编号、标题、来源地址、摘要、分值、引擎、元数据；`citation(n)` 产出引用结构 |
| `AiKnowledgeProvider` | 检索引擎扩展点：`search` / `upsert` / `remove` |
| `AiKnowledgeCatalog` | 集合登记簿端口（内置 `DatabaseKnowledgeCatalog`） |

门面 `Sandadmin\Module\Ai\AiKnowledgeService`：`ensureCollection`、`createCollection`、`upsertDocument`、`removeDocument`、`search`、`collections`、静态 `citations`。插件在 HTTP 之外入库：

```php
$knowledge = AiModuleFactory::fromConnection($connection)->knowledge;
$collection = $knowledge->ensureCollection($orgId, 'lvxu:statute', 'civil_code', '民法典');
$knowledge->upsertDocument($orgId, $collection->id, new AiKnowledgeDocument('civil-188', '《民法典》第一百八十八条', $text, '/lvxu/statute/civil-188', ['book' => 'general']));
```

隔离口径：集合解析只取 `org_id` 匹配、作用域命中、启用中的集合；引擎只收到这批集合，服务层再按集合编号与元数据复核命中；未登记引擎的集合被跳过。各引擎分值先在自身内归一到 0..1 再合并排序。

内置 `database` 引擎：正文按空行分段合并到约 800 字、超长段按 800 字窗口滑动并保留 120 字重叠；检索词中文取整词（≤4 字）加相邻两字、拉丁字母数字取整词，最多 12 个；以归一化小写文本 `LIKE` 取最多 400 条候选，应用层按词频对数、词长与标题命中打分，同一文档最多返回 2 个切片。正文与元数据未变化时不重切片；删除文档为软删并清掉切片，同来源键再次入库会复活。规模上来后应登记向量或全文引擎，而不是放宽候选上限。

对话接入：Agent 绑定 `knowledge_search` 并声明 `knowledgeScopes` 后，系统提示词会要求模型用 `[序号]` 标注来源；工具只能在 Agent 授权的作用域内检索，模型自报的 `scope` 只能再收窄。命中通过 `citation` 帧下发、汇总进 `done.citations`，并写入助手消息 `citations_json`（消息分页接口字段 `citations`）。引用结构：`index`、`title`、`source_uri`、`snippet`、`score`、`collection_id`、`document_id`、`chunk_id`、`engine`，编号一律字符串。

后台接口：`GET /api/admin/v1/ai/knowledge/collections?scope=`（`ai:knowledge:index`）、`POST /api/admin/v1/ai/knowledge/search`（`ai:knowledge:search`，请求体 `scope`、`query`、`limit`、`filters`，返回 `hits` 引用列表）。

