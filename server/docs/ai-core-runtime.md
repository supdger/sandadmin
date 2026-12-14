# SandAI 内置核心运行层契约

本文是 SandAI 1.x 内置能力的运行层与存储契约。表结构已落入正式迁移 `0033_add_ai_core_tables`（PostgreSQL 与 MySQL 双库同名配对）；本文 DDL 是该迁移的结构说明，改动表结构必须另出后续迁移并同步更新本文。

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
2. 工具组织白名单与操作人组织归属。
3. 操作人权限点。
4. 输入 JSON Schema 子集。
5. 高危工具一次性确认令牌。
6. 执行 handler。
7. 输出 Schema、脱敏、审计摘要。

Schema 子集只支持 object/array/string/integer/number/boolean、`properties`、`required`、`additionalProperties`、`items`、长度与数值范围、`enum`。根对象必须关闭额外属性；不支持引用、pattern、anyOf 或动态关键字。

高危确认令牌是 HMAC 签名的一次性令牌，绑定组织、操作人、工具名和规范化参数摘要。审计只记录脱敏后参数摘要与结果摘要，不记录原始秘密。

## 5. 表结构（PostgreSQL 15+）

```sql
CREATE TABLE sand_ai_usage (
    id                bigint        NOT NULL,
    org_id            bigint        NOT NULL,
    scene             varchar(64)   NOT NULL,
    operation         varchar(16)   NOT NULL,
    provider          varchar(64)   NOT NULL,
    model             varchar(128)  NOT NULL,
    prompt_tokens     bigint        NOT NULL,
    completion_tokens bigint        NOT NULL,
    cost_micros       bigint        NOT NULL,
    currency          char(3)       NOT NULL,
    latency_ms        integer       NOT NULL,
    succeeded         boolean       NOT NULL,
    failure_kind      varchar(32)   NULL,
    request_id        varchar(128)  NOT NULL,
    create_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_usage PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_usage_operation CHECK (operation IN ('chat', 'completion', 'structured')),
    CONSTRAINT ck_sand_ai_usage_failure_kind CHECK (failure_kind IS NULL OR failure_kind IN ('timeout', 'transport', 'rate_limited', 'provider', 'contract', 'unsupported')),
    CONSTRAINT ck_sand_ai_usage_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0 AND latency_ms >= 0)
);
CREATE INDEX ix_sand_ai_usage_org_time ON sand_ai_usage (org_id, create_time);
CREATE INDEX ix_sand_ai_usage_scene_time ON sand_ai_usage (scene, create_time);

CREATE TABLE sand_ai_tool_audit (
    id            bigint        NOT NULL,
    org_id        bigint        NOT NULL,
    actor_id      bigint        NOT NULL,
    request_id    varchar(128)  NOT NULL,
    tool          varchar(64)   NOT NULL,
    tier          varchar(16)   NOT NULL,
    state         varchar(16)   NOT NULL,
    error_code    varchar(64)   NULL,
    input_digest  char(64)      NOT NULL,
    output_digest char(64)      NOT NULL,
    latency_ms    integer       NOT NULL,
    create_time   timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_tool_audit PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_audit_tier CHECK (tier IN ('read', 'write', 'high_risk')),
    CONSTRAINT ck_sand_ai_tool_audit_state CHECK (state IN ('succeeded', 'failed', 'rejected')),
    CONSTRAINT ck_sand_ai_tool_audit_latency CHECK (latency_ms >= 0)
);
CREATE INDEX ix_sand_ai_tool_audit_org_time ON sand_ai_tool_audit (org_id, create_time);
CREATE INDEX ix_sand_ai_tool_audit_actor_time ON sand_ai_tool_audit (actor_id, create_time);

CREATE TABLE sand_ai_confirmation (
    nonce_hash  char(64)       NOT NULL,
    expire_time timestamptz(0) NOT NULL,
    create_time timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (nonce_hash)
);
CREATE INDEX ix_sand_ai_confirmation_expire_time ON sand_ai_confirmation (expire_time);

CREATE TABLE sand_ai_org_config (
    org_id                bigint        NOT NULL,
    enabled               boolean       NOT NULL,
    total_context_tokens  integer       NOT NULL,
    reserve_output_tokens integer       NOT NULL,
    period_token_quota    bigint        NOT NULL,
    cost_quota_micros     bigint        NOT NULL,
    cost_currency         char(3)       NOT NULL,
    create_time           timestamptz(0) NOT NULL,
    update_time           timestamptz(0) NOT NULL,
    delete_time           timestamptz(0) NULL,
    CONSTRAINT pk_sand_ai_org_config PRIMARY KEY (org_id),
    CONSTRAINT ck_sand_ai_org_config_budget CHECK (total_context_tokens > 0 AND reserve_output_tokens > 0 AND total_context_tokens > reserve_output_tokens),
    CONSTRAINT ck_sand_ai_org_config_quota CHECK (period_token_quota >= 0 AND cost_quota_micros >= 0),
    CONSTRAINT ck_sand_ai_org_config_currency CHECK (cost_currency ~ '^[A-Z]{3}$')
);

CREATE TABLE sand_ai_quota (
    org_id            bigint        NOT NULL,
    period_month      varchar(7)    NOT NULL,
    used_tokens       bigint        NOT NULL,
    used_cost_micros  bigint        NOT NULL,
    create_time       timestamptz(0) NOT NULL,
    update_time       timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month ~ '^[0-9]{4}-[0-9]{2}$')
);

CREATE TABLE sand_ai_quota_lease (
    lease_id             varchar(32)   NOT NULL,
    org_id               bigint        NOT NULL,
    period_month         varchar(7)    NOT NULL,
    reserved_tokens      bigint        NOT NULL,
    reserved_cost_micros bigint        NOT NULL,
    expire_time          timestamptz(0) NOT NULL,
    create_time          timestamptz(0) NOT NULL,
    CONSTRAINT pk_sand_ai_quota_lease PRIMARY KEY (lease_id),
    CONSTRAINT ck_sand_ai_quota_lease_amounts CHECK (reserved_tokens >= 0 AND reserved_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_lease_period CHECK (period_month ~ '^[0-9]{4}-[0-9]{2}$')
);
CREATE INDEX ix_sand_ai_quota_lease_org_period ON sand_ai_quota_lease (org_id, period_month);
CREATE INDEX ix_sand_ai_quota_lease_expire_time ON sand_ai_quota_lease (expire_time);
```

## 6. 表结构（MySQL 8.4 LTS+）

```sql
CREATE TABLE sand_ai_usage (
    id                bigint       NOT NULL,
    org_id            bigint       NOT NULL,
    scene             varchar(64)  NOT NULL,
    operation         varchar(16)  NOT NULL,
    provider          varchar(64)  NOT NULL,
    model             varchar(128) NOT NULL,
    prompt_tokens     bigint       NOT NULL,
    completion_tokens bigint       NOT NULL,
    cost_micros       bigint       NOT NULL,
    currency          char(3)      NOT NULL,
    latency_ms        int          NOT NULL,
    succeeded         tinyint(1)   NOT NULL,
    failure_kind      varchar(32)  NULL,
    request_id        varchar(128) NOT NULL,
    create_time       datetime     NOT NULL,
    CONSTRAINT pk_sand_ai_usage PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_usage_operation CHECK (operation IN ('chat', 'completion', 'structured')),
    CONSTRAINT ck_sand_ai_usage_failure_kind CHECK (failure_kind IS NULL OR failure_kind IN ('timeout', 'transport', 'rate_limited', 'provider', 'contract', 'unsupported')),
    CONSTRAINT ck_sand_ai_usage_amounts CHECK (prompt_tokens >= 0 AND completion_tokens >= 0 AND cost_micros >= 0 AND latency_ms >= 0)
) ENGINE=InnoDB;
CREATE INDEX ix_sand_ai_usage_org_time ON sand_ai_usage (org_id, create_time);
CREATE INDEX ix_sand_ai_usage_scene_time ON sand_ai_usage (scene, create_time);

CREATE TABLE sand_ai_tool_audit (
    id            bigint       NOT NULL,
    org_id        bigint       NOT NULL,
    actor_id      bigint       NOT NULL,
    request_id    varchar(128) NOT NULL,
    tool          varchar(64)  NOT NULL,
    tier          varchar(16)  NOT NULL,
    state         varchar(16)  NOT NULL,
    error_code    varchar(64)  NULL,
    input_digest  char(64)     NOT NULL,
    output_digest char(64)     NOT NULL,
    latency_ms    int          NOT NULL,
    create_time   datetime     NOT NULL,
    CONSTRAINT pk_sand_ai_tool_audit PRIMARY KEY (id),
    CONSTRAINT ck_sand_ai_tool_audit_tier CHECK (tier IN ('read', 'write', 'high_risk')),
    CONSTRAINT ck_sand_ai_tool_audit_state CHECK (state IN ('succeeded', 'failed', 'rejected')),
    CONSTRAINT ck_sand_ai_tool_audit_latency CHECK (latency_ms >= 0)
) ENGINE=InnoDB;
CREATE INDEX ix_sand_ai_tool_audit_org_time ON sand_ai_tool_audit (org_id, create_time);
CREATE INDEX ix_sand_ai_tool_audit_actor_time ON sand_ai_tool_audit (actor_id, create_time);

CREATE TABLE sand_ai_confirmation (
    nonce_hash  char(64) NOT NULL,
    expire_time datetime NOT NULL,
    create_time datetime NOT NULL,
    CONSTRAINT pk_sand_ai_confirmation PRIMARY KEY (nonce_hash)
) ENGINE=InnoDB;
CREATE INDEX ix_sand_ai_confirmation_expire_time ON sand_ai_confirmation (expire_time);

CREATE TABLE sand_ai_org_config (
    org_id                bigint   NOT NULL,
    enabled               tinyint(1) NOT NULL,
    total_context_tokens  int      NOT NULL,
    reserve_output_tokens int      NOT NULL,
    period_token_quota    bigint   NOT NULL,
    cost_quota_micros     bigint   NOT NULL,
    cost_currency         char(3)  NOT NULL,
    create_time           datetime NOT NULL,
    update_time           datetime NOT NULL,
    delete_time           datetime NULL,
    CONSTRAINT pk_sand_ai_org_config PRIMARY KEY (org_id),
    CONSTRAINT ck_sand_ai_org_config_budget CHECK (total_context_tokens > 0 AND reserve_output_tokens > 0 AND total_context_tokens > reserve_output_tokens),
    CONSTRAINT ck_sand_ai_org_config_quota CHECK (period_token_quota >= 0 AND cost_quota_micros >= 0),
    CONSTRAINT ck_sand_ai_org_config_currency CHECK (cost_currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB;

CREATE TABLE sand_ai_quota (
    org_id           bigint   NOT NULL,
    period_month     varchar(7) NOT NULL,
    used_tokens      bigint   NOT NULL,
    used_cost_micros bigint   NOT NULL,
    create_time      datetime NOT NULL,
    update_time      datetime NOT NULL,
    CONSTRAINT pk_sand_ai_quota PRIMARY KEY (org_id, period_month),
    CONSTRAINT ck_sand_ai_quota_amounts CHECK (used_tokens >= 0 AND used_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_period CHECK (period_month REGEXP '^[0-9]{4}-[0-9]{2}$')
) ENGINE=InnoDB;

CREATE TABLE sand_ai_quota_lease (
    lease_id             varchar(32) NOT NULL,
    org_id               bigint      NOT NULL,
    period_month         varchar(7)  NOT NULL,
    reserved_tokens      bigint      NOT NULL,
    reserved_cost_micros bigint      NOT NULL,
    expire_time          datetime    NOT NULL,
    create_time          datetime    NOT NULL,
    CONSTRAINT pk_sand_ai_quota_lease PRIMARY KEY (lease_id),
    CONSTRAINT ck_sand_ai_quota_lease_amounts CHECK (reserved_tokens >= 0 AND reserved_cost_micros >= 0),
    CONSTRAINT ck_sand_ai_quota_lease_period CHECK (period_month REGEXP '^[0-9]{4}-[0-9]{2}$')
) ENGINE=InnoDB;
CREATE INDEX ix_sand_ai_quota_lease_org_period ON sand_ai_quota_lease (org_id, period_month);
CREATE INDEX ix_sand_ai_quota_lease_expire_time ON sand_ai_quota_lease (expire_time);
```

## 7. 配额并发不变量

- `sand_ai_quota` 的组织+月行是同一配额桶的串行锁点；reserve/settle/release 都先锁它。
- 未过期 lease 的合计加已结算用量不得超过组织配额；限额为 0 表示该维度不限量；单笔 settle 不得超过该 lease 的预留额。
- lease 过期后不再挡住新预留，避免进程崩溃把组织永久锁死；正在执行的调用完成时仍可 settle，因为成本已经发生。
- `sand_ai_confirmation` 用单行 DELETE 的影响行数原子核销，双库语义一致。
- `sand_ai_usage` 与 `sand_ai_tool_audit` 是持续增长表，主键由应用层雪花发号器写入，接口输出时必须转字符串。

## 8. 明确不做的事

- 本文不授权执行生产建库或迁移。
- 0033 核心运行层本身不新增 HTTP 管理接口、不新增前端页面、不接入真实供应商密钥；0037 起的真实接入口径见下节。
- 工具审计不是业务审计日志的替代品；需要进入统一审计检索时，由上层把 `AiToolEvent` 再映射到审计 sink。

## 9. 真实供应商、会话与 SSE 配置口径（0037）

SandAI 后台配置入口使用 `/api/admin/v1/ai/providers` 与 `/api/admin/v1/ai/conversations`。`driver=openai` 覆盖 OpenAI 兼容接口（含 DeepSeek、OpenRouter），`driver=anthropic` 使用 Anthropic Messages API。`endpoint` 可以填供应商根地址或带 `/v1` 的地址，系统统一补全到 `/v1/models`、`/v1/chat/completions` 或 `/v1/messages`。

API Key 只以宿主 `SAND_CRYPTO_KEY` 信封加密密文落入 `sand_ai_provider.key_ciphertext`，并绑定组织号；接口只返回 `has_key` 与 `key_last4`。密钥不进入日志、审计、异常、SSE 帧或工具结果。更换密钥时在编辑请求中重新提交 `api_key`；不提交该字段则保留原密文，但改动上游 origin（协议、主机或端口）时必须同时重新提交密钥，避免旧密钥被送到新地址。

出站地址先过 SSRF 闸门：远端供应商必须 HTTPS；只有部署白名单内的本地模型地址可以 HTTP/HTTPS。禁止环回、私网、链路本地、组播、保留与云元数据地址；连接时钉住已解析 IP，TLS 仍按原主机名校验证书。测试连接返回真实延迟与中文原因，不把上游响应原文或密钥回显给前端。

会话与消息落 `sand_ai_conversation`、`sand_ai_message`，雪花编号在接口统一输出字符串；所有读改同时带 `org_id` 与操作人 `actor_id`。当前宿主仍是单组织部署，后台入口使用 `SingleOrgContext::DEFAULT_ORG_ID`；仓储与服务已经按组织字段隔离，未来多组织身份落地时不得放宽这层查询。SSE 对话帧为 `delta`、`tool_start`、`tool_result`、`a2ui`、`error`、`done`。A2UI 只放行 v1.0 官方信封与 Card/Column/Row/List/Text/Divider/Button 白名单子集，未知组件、未知字段、内联危险文本和危险协议一律拒绝。

内置只读工具为 `system_health`、`audit_log_summary`、`task_queue_status`、`org_role_stats`。每次调用仍走 `AiToolSandbox`：组织归属、真实权限码、输入输出 Schema、脱敏与审计一项不绕过。对应权限码分别是 `ai:health:index`、`ai:audit:index`、`ai:task:index`、`ai:org:index`。
