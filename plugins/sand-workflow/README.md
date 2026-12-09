# SandWorkflow 工作流插件（第一阶段）

SandWorkflow 是 SandAdmin 1.x 的官方工作流后端插件。第一阶段交付流程定义、不可变版本、流程实例、审批任务、审批记录与流转事件出箱的后端内核，不包含流程设计器前端。

许可证：MIT，见 `LICENSE`。

## 边界

- 只接入 SandAdmin 1.x 插件契约，宿主唯一安装管理内核是 `server/src/Module/Package/PackageOps.php`。
- 不引用已经下线的 `sand-package`。
- 不修改宿主 `server/src` 核心文件，不写宿主 `server/database/migrations/`。
- 所有插件代码、迁移、契约与测试都在本目录内。
- 插件接口统一挂在 `/api/admin/v1/plugin/sand-workflow/` 前缀下；权限码域段为 `sand_workflow`。

`manifest.json` 是宿主安装闸消费的清单；`plugin.json` 与内容保持一致，用于本阶段对插件声明的直接阅读与校验。

## 目录

- `server/src/`：TypePHP 后端内核，全部文件启用 `declare(strict_types=1)`。
- `server/src/Service/WorkflowEngine.php`：状态机与审批引擎。
- `server/src/Service/FlowSchemaValidator.php`：JSON Schema 与图语义校验。
- `server/src/Infra/WorkflowStore.php`：Doctrine DBAL 数据访问层，显式列清单，不用 `SELECT *`。
- `server/src/Infra/SnowflakeGenerator.php`：雪花发号器（41 位毫秒 + 13 位节点 + 9 位序列）。
- `migrations/pgsql/`、`migrations/mysql/`：成对升级与回退 SQL。
- `contract/openapi.yaml`：OpenAPI 契约片段，统一声明路由、权限码与错误码。
- `schema/flow-schema.json`：流程定义 JSON Schema。
- `tests/`：单元测试与真实 PostgreSQL/MySQL 集成测试。

## 表结构

全部运行时表使用 64 位雪花 `bigint` 主键；接口层输出字符串。每表带 `org_id`，并以 `(org_id, ...)` 唯一约束承担幂等防线。

| 表 | 用途 |
| --- | --- |
| `sand_workflow_definition` | 流程定义草稿头与当前发布版本指针 |
| `sand_workflow_version` | 不可变流程版本，含 schema JSON、校验和、发布幂等键 |
| `sand_workflow_instance` | 流程实例，含业务关联、表单变量、实例幂等键、乐观锁版本 |
| `sand_workflow_token` | 执行令牌，支撑条件分支与并行汇聚 |
| `sand_workflow_task` | 审批任务席位，含或签/会签/比例签、超时策略与创建幂等键 |
| `sand_workflow_record` | 审批、转审、退回、撤回、终止、系统动作记录，含动作幂等键 |
| `sand_workflow_outbox` | 实例与任务事件出箱，事务内写入，供宿主事件出口转发 |

## 流程模型

流程是 JSON 文档，节点类型为：

- `start`：开始节点；
- `approve`：审批节点；
- `condition`：条件分支节点；
- `parallel` / `join`：并行拆分与汇聚；
- `end`：结束节点。

发布前校验 JSON Schema、节点连通、无环、开始节点可达、并行分支必须进入对应汇聚节点。版本发布后不可变。

审批节点支持：

- `any`：或签，先到先得；
- `all`：会签，全票通过；
- `ratio`：按比例通过；
- `timeout.action`：`remind` 提醒、`escalate` 升级、`approve` 自动通过。

## 并发与幂等

- 所有实例变更在事务内先对流程实例行执行 `SELECT ... FOR UPDATE`。
- 可变行带 `version` 乐观锁版本。
- 审批动作带 `request_id`，数据库层由 `sand_workflow_record` 的唯一键兜底，重复提交返回原语义或明确冲突，不重复流转。
- 或签多个任务席位共享同一令牌；第一个成功者推进令牌，其余并发请求只能拿到明确冲突错误。
- 并行汇聚用父令牌计数分支到达数，只有最后一个到达分支推进汇聚后的节点。
- 超时扫描使用稳定扫描日幂等键，重复扫描不重复提醒、不重复升级、不重复自动通过，也不额外消耗业务动作幂等槽位。

## 本地验证

需要 PHP 8.4、Composer、Docker。宿主依赖安装在 `server/vendor` 后，在插件目录执行：

```bash
php ../../server/vendor/bin/phpunit --configuration phpunit.xml
```

集成测试默认连接：

- PostgreSQL：`127.0.0.1:15432`，数据库 `sandwf`；
- MySQL：`127.0.0.1:13306`，数据库 `sandwf`。

也可以用环境变量覆盖：`SAND_WORKFLOW_PG_HOST`、`SAND_WORKFLOW_PG_PORT`、`SAND_WORKFLOW_PG_DB`、`SAND_WORKFLOW_PG_USER`、`SAND_WORKFLOW_PG_PASSWORD`，MySQL 对应前缀是 `SAND_WORKFLOW_MYSQL_`。

测试覆盖：迁移升级→回退→再升级、多组织隔离、或签/会签/比例签、转审、退回、撤回、终止、条件分支、并行汇聚、超时提醒/升级/自动通过，以及两个独立数据库连接、两个独立 PHP 进程的并发审批竞态。

## 第一阶段未做事项

- 不含 React 流程设计器与管理端页面；
- 宿主实际 zip 打包、签名、catalog 登记、真实宿主安装验收不在本阶段；
- 控制器是契约形状下的后端适配层，最终 HTTP 装配由宿主内核构建期路由与统一请求上下文完成。
