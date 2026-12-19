# SandWorkflow 工作流插件

SandWorkflow 是 SandAdmin 1.x 的通用审批工作流插件，提供流程定义、版本发布、实例流转、会签/或签/比例签、退回、转办、加签、抄送和审批终态事件出箱投递能力，供 OA 合同审批和后续业务流程复用。

许可证：MIT，见 `LICENSE`。

## 边界

- 插件代码、迁移、契约、前端和测试都在 `server/plugin/sand-workflow/` 内，不放 `vendor/`，不改宿主 `server/config/` 核心文件。
- 接口统一挂在 `/api/admin/v1/plugin/sand-workflow/`；权限码域段为 `sand_workflow`。
- 路由和权限以 `contract/openapi.yaml` 为权威，构建期由 `php tools/contract-build` 统一收集并生成宿主执行表；`config/route.php` 与 `config/route.generated.php` 是生成薄壳，不手写业务路由。
- 生产请求身份只认宿主内核会话与 v1 权限码。Webman 薄壳会覆盖客户端自报的 `X-Org-Id`/`X-Actor-Id`；插件不自建登录、用户、权限或租户体系。
- 迁移只声明 PG/MySQL 两套方言文件，由宿主迁移执行器统一执行；插件不带私有安装器、迁移台账或 `vendor/`。
- HTTP 请求优先使用宿主注入的 `sand_workflow` 命名连接；宿主还没自动装配插件命名连接时，才回落到 `SAND_WORKFLOW_*` 显式环境配置，并在请求结束关闭临时连接。

## 目录

- `server/src/Service/WorkflowEngine.php`：状态机与审批引擎。
- `server/src/Http/WorkflowHttpApi.php`：REST 协议适配层，输出统一信封、字符串雪花号与游标分页。
- `app/controller/ApiController.php`：Webman 薄壳，做宿主身份、权限和协议转换。
- `app/functions.php`、`config/autoload.php`：标准 Webman 插件自动加载入口。
- `config/route.php`、`config/route.generated.php`：契约生成的路由薄壳和路由表。
- `server/src/Infra/WorkflowStore.php`：Doctrine DBAL 数据访问层，显式列清单，不用 `SELECT *`。
- `server/src/Service/OutboxDispatcher.php`、`CallbackSigner.php`、`HttpEventSender.php`：审批终态异步投递、重试与 HMAC-SHA256 签名。
- `plugin-web/sand-workflow/`：React 19 + TypeScript + Semi Design 插件前端源；宿主构建期收集到 `admin-web/src/plugins/sand-workflow/`。
- `migrations/pgsql/`、`migrations/mysql/`：升级与回退 SQL。
- `contract/openapi.yaml`：OpenAPI 权威契约片段。
- `schema/flow-schema.json`：流程定义 JSON Schema。
- `tests/`：单元测试、数据库集成测试与真实 HTTP 服务测试。

## API 能力

- 流程定义：列表、详情、新建首版、修改、启用、停用、删除、版本发布、版本历史、版本详情、非当前版本停用。
- 流程实例：列表、发起、详情、流转轨迹、撤回、终止。
- 审批中心：`GET /tasks?view=todo|done|mine|cc` 对应待我审批、我已审批、我发起的、抄送我的；统一 `{items,next_cursor}` 游标分页。
- 审批动作：同意、驳回、退回指定前置节点、转审、加签。动作必须带 `Idempotency-Key`，重复键返回首次语义，不同载荷返回 409。
- 抄送：审批节点 `cc` 用户会收到抄送，`POST /copies/{copy_id}/read` 标记已读。
- 所有雪花编号在 JSON 输出中是字符串；输入可传数字或数字字符串，服务端统一转成 64 位整数。

## 终态事件回调

审批实例进入 `completed`、`rejected`、`withdrawn`、`terminated` 时，在同一事务里写入 `sand_workflow_outbox`，之后由出箱投递器异步 POST 给业务插件；业务处理结果不回写审批状态。

- 事件版本：`sand-workflow-terminal-v1`。
- 头：`X-Sand-Workflow-Signature`、`X-Sand-Workflow-Timestamp`、`X-Sand-Workflow-Event-Key`、`X-Sand-Workflow-Key-Id`。
- 签名：`HMAC-SHA256(<timestamp>\n<body>)`，头值形状是 `sha256=<hex>`。
- 接收方必须按 `event_key` 幂等去重；失败事件可安全重投。

## 前端工作台

`plugin-web/sand-workflow/` 提供流程定义列表、可视化流程编排器、审批中心、实例详情和流转时间线。页面使用宿主共享的 React 19、Semi Design 与权限模型，所有写操作显式携带 `Idempotency-Key`。

## 表结构

全部运行时表使用 64 位雪花 `bigint` 主键；接口层输出字符串。每表带 `org_id`，并以 `(org_id, ...)` 唯一约束承担幂等防线。核心表为 `sand_workflow_definition`、`sand_workflow_version`、`sand_workflow_instance`、`sand_workflow_token`、`sand_workflow_task`、`sand_workflow_record`、`sand_workflow_copy`、`sand_workflow_outbox`。

## 本地验证

在宿主仓库根目录执行：

```bash
php tools/contract-build --check
cd server && vendor/bin/phpunit -c plugin/sand-workflow/phpunit.xml --testsuite unit
cd server && vendor/bin/phpstan analyse -c plugin/sand-workflow/phpstan.neon.dist --no-progress --memory-limit=512M
cd admin-web && pnpm collect:plugins && pnpm typecheck
```

在宿主联调时不要在插件目录执行 `composer install`；本仓运行使用宿主 `server/vendor/`，`composer.lock` 只作独立插件包依赖锁定证据，`vendor/` 一律不进仓库。数据库集成测试需要已经存在的 PostgreSQL/MySQL 测试库，并通过 `SAND_WORKFLOW_DB_DRIVER`、`SAND_WORKFLOW_PG_*` 或 `SAND_WORKFLOW_MYSQL_*` 显式配置；定时投递终态事件还要配置 `SAND_WORKFLOW_CALLBACK_URL`、`SAND_WORKFLOW_CALLBACK_SECRET`，可选 `SAND_WORKFLOW_CALLBACK_KEY_ID`。
