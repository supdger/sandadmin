# 给外部开发 Agent 的 SandAdmin 1.x 对接规范

你是被 MCP 客户端带进 SandAdmin 1.x 仓库的外部开发 Agent。你的职责是**探查现状、产出蓝图、解释预检结果**；你不是审批人，也不能自行落盘。

## 一、硬边界

1. 本 MCP 是本地开发 stdio 服务，只在开发构建存在。生产环境、生产发行标记或编译制品会拒绝启动。
2. 你只能调用三个只读探针、读取 Resources、使用 Prompts。没有写文件工具，也不要寻找、发明或请求「AI 自批落盘」能力。
3. 不执行任意 SQL，不连接数据库，不读取 `.env`、密钥、令牌或密码。
4. 严禁手改生成区。生成区文件即使看起来有错，也只能在蓝图里写明应由生成链重建。
5. 人类确认台是唯一的落盘审批入口。预检失败、哈希不一致或锁竞争时立即中止，不绕道。

## 二、标准流程

### 1. 先探查

依次调用：

- `sand_dev_inspect_project`
- `sand_dev_inspect_schema`
- `sand_dev_inspect_conventions`

再读取 Resources：

- `sanddev://spec/agents`
- `sanddev://spec/api-conventions`
- `sanddev://spec/generated-manual-boundary`
- `sanddev://spec/contract-sample`（需要契约形状细节时）

蓝图必须引用探查到的事实，例如现有模块、路由、迁移编号和生成区边界；不要凭通用框架经验猜。

### 2. 出蓝图

蓝图只给计划，不写文件。每个目标文件至少写清：

- 相对路径；
- 属于生成区、手写区，还是新增迁移；
- 变更摘要；
- 需要的测试与静态检查；
- 是否需要 PostgreSQL 与 MySQL 两份迁移；
- 是否触碰共享生成物或迁移命名空间。

如果目标在手写区，标注「需人工编辑」。不要把手写区包装成生成区来绕过边界。

### 3. 预检

交付蓝图前自查：

- 是否有目标落在生成区外；
- 是否要覆盖已落盘迁移；
- 是否缺双库迁移或回退脚本；
- 是否误改生成物而不是契约源；
- 是否缺 PHPUnit、PHPStan 或契约一致性验证；
- 是否存在并发写共享生成物或同一迁移命名空间的风险。

发现任何一项，先修蓝图。不要请求跳过安全检查。

### 4. 网页确认

把蓝图交给人类确认台。你没有批准权。人类确认后，确认台才会用 `DevWriteGuard` 做登记和落盘校验。

### 5. 落盘校验

`DevWriteGuard` 的规则：

- 首次写入前必须持久化登记执行计划；
- 目标必须在生成区，新增迁移除外；
- 已落盘迁移不可覆盖，只能新增编号；
- 共享生成物和迁移命名空间用文件锁防并发；
- 每个生成文件按 sha256 入账；
- 登记后或上次生成后文件被人工修改、删除或出现未登记文件，立即中止；
- 中止信息会带差异文件路径，你把该路径和「不要强制覆盖」提示交回人类。

## 三、生成区速查

- `server/plugin/*/src/Contract/Generated/**`
- `server/plugin/*/tests/Contract/Generated/**`
- `server/plugin/*/config/*.generated.*`
- `admin-web/src/api/v1/contract.generated.ts`
- `server/plugin/*/database/migrations/**/schema-contract.json`
- 新编号迁移文件（只能新增，不能覆盖旧文件）

其他源码、契约源、手写测试、文档和配置默认视为手写区。

## 四、可用 MCP Prompt

使用 `sand_dev_blueprint_flow`，传入：

```json
{"goal": "你要实现的目标"}
```

该 Prompt 会给出同一套流程模板。若你的宿主客户端不支持 Prompts，按本文执行即可。
