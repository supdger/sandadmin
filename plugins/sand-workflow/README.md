# SandWorkflow 工作流插件（第二阶段）

SandWorkflow 是 SandAdmin 1.x 的官方工作流插件。第二阶段在第一阶段状态机与双库迁移之上，补齐流程定义 REST API、审批中心 API、React 工作台、审批终态事件出箱投递与签名验签契约，供 OA 和业务插件接入审批流。

许可证：MIT，见 `LICENSE`。

## 边界

- 只接入 SandAdmin 1.x 插件契约，宿主唯一安装管理内核是 `server/src/Module/Package/PackageOps.php`。
- 不引用已经下线的 `sand-package`，不修改宿主 `server/src` 或 `web/src`。
- 所有插件代码、迁移、契约、前端与测试都在本目录内。
- 插件接口统一挂在 `/api/admin/v1/plugin/sand-workflow/` 前缀下；权限码域段为 `sand_workflow`。
- 多组织数据访问全部由引擎强制带 `org_id` 过滤。`X-Org-Id`、`X-Actor-Id` 是宿主可信身份链注入的内部上下文，插件不接受请求体里的组织号；部署时必须由宿主网关鉴权、覆盖并清理外部同名头。插件不自建登录、用户、权限或租户体系。

`manifest.json` 是宿主安装闸消费的清单；`plugin.json` 与其保持一致，用于直接阅读与校验。

## 目录

- `server/src/Service/WorkflowEngine.php`：状态机与审批引擎。
- `server/src/Http/WorkflowHttpApi.php`：REST 协议适配层，输出统一信封、字符串雪花号与游标分页。
- `app/controller/ApiController.php`、`config/route.generated.php`：Webman 薄壳与声明式路由表。
- `server/src/Service/FlowSchemaValidator.php`：JSON Schema 与图语义校验。
- `server/src/Infra/WorkflowStore.php`：Doctrine DBAL 数据访问层，显式列清单，不用 `SELECT *`。
- `server/src/Service/OutboxDispatcher.php`、`CallbackSigner.php`、`HttpEventSender.php`：审批终态异步投递、重试与 HMAC-SHA256 签名。
- `web/`：React 19 + TypeScript + Semi Design 插件前端源，构建期由宿主收集。
- `migrations/pgsql/`、`migrations/mysql/`：成对升级与回退 SQL。
- `contract/openapi.yaml`：OpenAPI 权威契约片段；根目录 `openapi.yaml` 是同字节副本，便于按插件包根路径阅读。
- `schema/flow-schema.json`：流程定义 JSON Schema。
- `tests/`：单元测试、真实 PostgreSQL/MySQL 集成测试与真实 HTTP 服务测试。

## API 能力

- 流程定义：列表、详情、新建首版、修改、启用、停用、删除、版本发布、版本历史、版本详情、非当前版本停用。
- 流程实例：列表、发起、详情、流转轨迹、撤回、终止。
- 审批中心：`GET /tasks?view=todo|done|mine|cc` 对应待我审批、我已审批、我发起的、抄送我的；统一 `{items,next_cursor}` 游标分页。
- 审批动作：同意、驳回、退回指定前置节点、转审、加签。动作必须带 `Idempotency-Key`，重复键返回首次语义，不同载荷返回 409。
- 抄送：审批节点 `cc` 用户会收到抄送，`POST /copies/{copy_id}/read` 标记已读。
- 所有雪花编号在 JSON 输出中是字符串；输入可传数字或数字字符串，服务端统一转成 64 位整数。

## 终态事件回调

审批实例进入 `completed`、`rejected`、`withdrawn`、`terminated` 时，在同一事务里写入 `sand_workflow_outbox`。`OutboxDispatcher` 之后异步投递，业务处理结果不回写审批状态。

- 事件版本：`sand-workflow-terminal-v1`。
- 正文：canonical JSON，含 `event_key`、`event_type`、`org_id`、`instance_id`、`definition_id`、`version_id`、`business_type`、`business_id`、`terminal_state`、`started_by`。
- 头：`X-Sand-Workflow-Signature`、`X-Sand-Workflow-Timestamp`、`X-Sand-Workflow-Event-Key`、`X-Sand-Workflow-Key-Id`。
- 签名：`HMAC-SHA256(<timestamp>\n<body>)`，头值形状是 `sha256=<hex>`。
- 重试：失败保留 `failed` 并增加 `attempt_count`，之后可安全重投；接收方必须按 `event_key` 幂等去重。

`CallbackSigner` 同时提供本地验签实现；`POST /events/verify` 是受权限保护的对等验签接口，便于业务插件联调。

## 前端工作台

`web/` 提供：

- 流程定义列表、搜索、状态筛选、游标加载、启停、删除确认、版本历史与版本停用；
- 可视化流程编排器，支持开始、审批人、会签/或签/比例签、条件分支、并行拆分、并行汇聚、结束节点，本地校验无环、单开始、结束可达、并行必须有汇聚、审批人必填；
- 审批中心四个视图、状态筛选、快捷审批抽屉、实例详情与流转时间线；
- 全简体中文 locale，权限码守卫，所有写操作显式携带 `Idempotency-Key`。

## 表结构

全部运行时表使用 64 位雪花 `bigint` 主键；接口层输出字符串。每表带 `org_id`，并以 `(org_id, ...)` 唯一约束承担幂等防线。

| 表 | 用途 |
| --- | --- |
| `sand_workflow_definition` | 流程定义草稿头与当前发布版本指针 |
| `sand_workflow_version` | 不可变流程版本，含 schema JSON、校验和、发布幂等键 |
| `sand_workflow_instance` | 流程实例，含业务关联、表单变量、实例幂等键、乐观锁版本 |
| `sand_workflow_token` | 执行令牌，支撑条件分支与并行汇聚 |
| `sand_workflow_task` | 审批任务席位，含或签/会签/比例签、超时策略与创建幂等键 |
| `sand_workflow_record` | 审批、驳回、加签、转审、退回、撤回、终止、系统动作记录 |
| `sand_workflow_copy` | 抄送记录与已读时间 |
| `sand_workflow_outbox` | 实例与任务事件出箱，事务内写入，终态事件供异步投递 |

## 本地验证

需要 PHP 8.4、Composer、Docker。插件目录执行：

```bash
composer install
vendor/bin/phpunit
```

集成测试默认连接 PostgreSQL `127.0.0.1:15432` 和 MySQL `127.0.0.1:13306`，数据库均为 `sandwf`。可用 `SAND_WORKFLOW_PG_*`、`SAND_WORKFLOW_MYSQL_*` 环境变量覆盖。插件运行时没有内置数据库账号默认值，部署必须显式配置 `SAND_WORKFLOW_DB_DRIVER` 和对应连接变量；定时投递终态事件还要配置 `SAND_WORKFLOW_CALLBACK_URL`、`SAND_WORKFLOW_CALLBACK_SECRET`，可选 `SAND_WORKFLOW_CALLBACK_KEY_ID`。

测试覆盖：迁移升级→回退→再升级、定义与版本生命周期、真实 HTTP 完整审批闭环、会签/或签/比例签、退回、转审、加签、驳回、撤回、终止、抄送、跨组织 404、错误操作人 403、幂等重试、终态事件失败重投与签名校验，以及两个独立 PHP/数据库连接进程经真实 HTTP 并发审批的防重。
