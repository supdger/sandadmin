# Astra 6.3 独立深审与定案补全报告（1.x CRUD 开发 MCP）

- 模型：gpt-6.3-astra (high, read-only) | RC=0 | 耗时=619s

# Astra 6.3 独立深审与定案补全报告

**评审对象**　《SandAdmin 1.x「项目感知型 CRUD MCP」高标准设计方案》Fable 5.2 主设计稿第 0–4.6 节  
**评审结论**　**有条件通过架构方向，原稿退回修订。按本报告补齐 P0 后方可进入施工。**

**源码基线**　[ `a38bc50de2e2a074aa7de7c8ad5c2a83b4857ba3` ](https://github.com/supdger/sandadmin/tree/a38bc50de2e2a074aa7de7c8ad5c2a83b4857ba3)

本次直接读取该提交的 Git 对象，核对了契约生成器、迁移执行器、编号策略、CI、前端收集机制及规则原文。当前工作树实际为旧分支，未找到独立的 `fable-design.md`，设计稿以用户所附全文为准。本地缺少指定远端跟踪引用，GitHub CLI 联网核对分支头的审批请求未通过，因此本报告不声称已核实远端最新 HEAD。

全文采用以下路径缩写。

- `H/` = `server/plugin/sandadmin/`
- `M/` = `server/plugin/sandadmin/database/migrations/`
- `W/` = `admin-web/`
- `T/` = `tools/crud-mcp/`

下文区分源码现状与新增设计规范。所有验收数字均为本方案建议的施工门槛，未经实测的性能指标另行注明。

---

# 一、对 Fable 5.2 主设计稿的独立深审

## 1.1 总体裁定

Fable 抓住了两个真正的问题。

1. 项目知识已经大量存在于仓库，让开发者重复填写是一种浪费。
2. 业务代码风格随项目演化，独立维护一套业务模板容易失真。

**保留「项目探测、真实样例、确定性生成、AI 完成业务、仓库门禁验收、可恢复写入」六项核心设计。**

但原稿有四个足以导致一期失败的盲区。

| 致命盲区 | 可能结果 |
|---|---|
| 把字符串改名等同于业务切片迁移 | 代码可以编译，却操作错误的数据、权限或关联表 |
| 把 `contract-build` 视为几个已知文件的刷新命令 | 事务之外覆盖共享文件、插件路由，甚至删除已有文件 |
| 把数据库结构清单留到最后交给 CI 补 | 迁移执行器先拒绝执行，CI 无法走到清单复核 |
| 把 `plan_id` 等同于授权与幂等机制 | 并发覆盖、重复落盘、误回滚手写代码 |

因此，建议将一期架构收敛为：

```text
自然语言需求
    ↓
Project Probe ── 项目事实、来源、漂移、可信度
    ↓
Normalized Spec ── 命名表、字段、增长策略、动作
    ↓
Planner ── 冲突检查、依赖闭包、完整候选差异
    ├── Exact Emitter：迁移、契约、编号元数据
    └── Draft Emitter：受约束的样例改写、施工简报
    ↓
隔离候选树 ── contract-build、全量差异检查
    ↓
事务协调器 ── 锁、前置条件、快照、日志、恢复
    ↓
AI 补齐业务逻辑
    ↓
Verifier ── 离线检查、三库证据、真实浏览器验收
```

五个 MCP 工具名称保留，不增加第六个工具。

**核心裁定：样例可以提供代码风格，不能承担正确性证明。正确性必须由规格、约束和真实行为测试共同证明。**

---

## 1.2 P0——施工前必须解决

### P0-01　全局字符串替换必须取消

原稿提出的「长词优先、整词匹配」无法保证正确。

| 输入或样例 | 失败方式 |
|---|---|
| `post` → `mcp_server` | `PostService`、`postsIndex`、`post_id` 的词边界不同 |
| `post` → `post_category` | 新名称包含旧名称，多轮替换可能再次命中 |
| `category`、`person`、`status` | 简单追加 `s` 产生错误复数 |
| `POST` | 可能同时表示 HTTP 方法、权限常量、岗位资源 |
| `PostService` | SQL 中的 `sand_system_user.post_id` 属于其他表 |
| `announcement` | 页面路径为 `/data/notice`，API 为 `/announcements` |
| `mcp-server` 与 `mcp_server` | 经 PHP 常量生成后可能变成相同名称 |

真实反例已经存在。

- `H/src/Module/Org/PostService.php:57–63,195–223` 包含 `user_count` 子查询和用户表关联。
- `W/src/pages/org/posts/PostsPage.tsx` 包含跳转用户页并按岗位筛选的行为。
- `contract/openapi.yaml:673–716` 中公告接口的 `store/create`、`destroy/delete`、`show/index` 并非简单同名映射。
- `H/src/Contract/Build/PhpEmit.php:615–629` 会把 `:`、`-` 归一为 `_`。

仅扫描样例表字段，无法发现上述全部业务依赖。

**定案：采用符号分类、词法定位、一次替换、残留检查四步机制。**

1. 生成不可变 `NameMap`，分别保存单数、复数、PascalCase、camelCase、snake_case、kebab-case、权限键、常量名、表名、操作名。
2. PHP 使用 `token_get_all()` 定位标识符。TS/TSX 使用项目已有 TypeScript Compiler API 定位标识符、属性和字面量。
3. SQL 表名、URI、权限码、错误码、i18n key 分类别进行完整值映射。禁止对普通字符串、注释、正则和任意 SQL 做通用替换。
4. 所有替换按照原始偏移量一次完成，禁止对替换结果继续匹配。
5. 不规则复数使用小型确定词典，无法推导时允许可选 `names.plural` 覆盖。
6. 未识别的跨模块依赖、动态 SQL、拼接权限、共享控制器方法全部进入风险清单。不具备安全改写条件时只生成施工指引。

例如：

```json
{
  "resource": "mcp_server",
  "plural": "mcp_servers",
  "class": "McpServer",
  "variable": "mcpServer",
  "collection": "mcpServers",
  "table": "sand_system_mcp_server",
  "api": "/api/admin/v1/mcp-servers",
  "parameter": "mcp_server_id",
  "permission": "system:mcp-server",
  "constant": "MCP_SERVER"
}
```

其中 `system:mcp-server` 是本方案建议的新命名，符合当前权限正则，仍须经过生成常量碰撞检查。

**必须增加独立的施工清单。** `CRUD-TODO` 仅用于开发者定位，不能以删光注释作为完成证明。所有草稿必须记录待完成的字段映射、关联依赖、鉴权、审计、测试断言和禁止残留的样例符号。

---

### P0-02　共享文件必须使用结构化变更

`contract/openapi.yaml` 与 `database/id-strategy.json` 禁止直接依赖正则寻找下一段标题再插入文本。

建议实现以下操作模型。

| 文件 | 允许的结构化操作 |
|---|---|
| `contract/openapi.yaml` | `add_path_operation`、`add_permission_menu`、`add_sidebar_menu`、`add_error` |
| `H/database/id-strategy.json` | 经策略判定的 `add_table_metadata` |
| `M/schema-contract.json` | 仅接受真实参考库构建器生成的完整候选 |
| `M/mysql/schema-contract.json` | 同上 |

处理顺序固定。

```text
读取原始字节
→ 严格解析并拒绝重复键
→ 在内存模型执行类型化操作
→ 校验跨节点引用与唯一性
→ 格式保留式局部写回
→ 重新解析
→ 比较预期语义差异
→ 比较非目标区域原始字节
```

`Symfony YAML` 可以承担语义解析。整份 YAML 重新 dump 会产生大量无关差异，因此写回使用经过验证的节点区间定位。遇到无法确定边界的 YAML 结构、别名、合并键或异常格式，返回 `UNSUPPORTED_DOCUMENT_LAYOUT`。

每个变更必须满足：

- 同一条内容已存在且语义相同，返回 `noop`。
- 同键不同内容，返回 `STRUCTURAL_CONFLICT`。
- 非目标节点发生语义变化，拒绝写入。
- 非目标区域发生无关格式变化，拒绝写入。
- `${path}+${method}` 冲突检查须归一化路径参数，`/{id}` 与 `/{post_id}` 视作同一路由形态。
- 同时检查 operationId、PHP 常量名、菜单 key、前端路径、权限码及错误码。
- `x-admin-permissions`、`x-mcp-tools`、生产 MCP 权限及工具登记不得由普通 CRUD 自动新增。

原稿所称「四处追加」只是一种常见情形，不能作为契约完整性的定义。

---

### P0-03　`contract-build` 的真实写入范围远大于原稿

实查 `H/src/Contract/Build/ContractBuild.php:131–184,334–375`，构建器至少涉及：

| 生成物 | 原稿覆盖情况 |
|---|---|
| `H/contract/openapi.yaml` | 遗漏 |
| `H/config/route.generated.php` | 已覆盖 |
| `H/config/plugin-routes.generated.json` | 遗漏 |
| `H/config/connection-budget.generated.json` | 遗漏 |
| `H/src/Contract/Generated/PluginHttpInvoker.php` | 遗漏 |
| `PermissionRegistry.php`、`ErrorCodeRegistry.php` | 已覆盖 |
| `McpToolRegistry.php` | 遗漏 |
| `H/resource/translations/zh_CN/error.php` | 遗漏 |
| `W/src/api/v1/contract.generated.ts` | 已覆盖 |
| `H/tests/Contract/Generated/**` | 部分覆盖 |
| 其他插件的 `config/route.php` 与 `route.generated.php` | 遗漏 |

更关键的是，该构建器会调用 `unlink()` 清理孤儿生成测试。

因此，直接在原工作区运行构建器会破坏原稿承诺的事务边界。

**定案：在隔离候选树执行完整构建。**

- 候选树包含构建器实际读取的所有宿主、插件片段及 legacy 路由入口。
- `plan_crud` 对原工作树保持零写入，精确预览允许使用受管的临时隔离副本。
- 构建前后进行全量文件树比较，逐文件列出新增、修改和删除。
- 一期发现插件写入、未知产物或删除操作直接阻断。
- 事务协调器统一安装经过审核的生成字节，不在原树直接运行写模式构建。
- 回滚恢复原始生成物快照，禁止依赖重新执行构建器恢复旧状态。

另须注意，`H/src/Contract/SourceHash.php` 的源摘要仅覆盖契约源字节及固定生成器版本行，不能替代完整计划指纹。

---

### P0-04　数据库离线与连库流程存在实际死锁

这是原方案最容易低估的问题。

实查以下文件：

- `H/src/Infra/Migration/MigrationRunner.php:1038–1079`
- `H/src/Infra/Migration/MigrationSchema.php:94–149`
- `H/tests/Integration/Infra/Migration/build-reference-schema-contract.php`
- `.github/workflows/merge-gates.yml:305–332,441–472`

真实流程中，迁移执行器会校验结构清单、SQL 摘要、步骤及回退终态。CI 又先运行迁移，再重新生成参考清单进行字节比较。

因此，**只提交新增 SQL，企图让既有 CI 自动补清单，无法形成闭环。**

此外，存在原稿遗漏的硬编码测试。

| 文件 | 当前固定条件 |
|---|---|
| `H/tests/Unit/Infra/Migration/MysqlMigrationPairingTest.php:36,49` | 固定版本列表和 `assertCount(40)` |
| `H/tests/Integration/Infra/Migration/MigrationRunnerTest.php:104–138,268,556,643` | 固定 40、37、39 及回退序列 |

新增 `0041` 后，即便两份结构清单正确，这些测试仍会失败。

**施工前必须单独完成一次迁移测试适配。** 保留历史版本断言、最低版本覆盖、对象状态检查与回退序列，将当前总版本数提取为受校验的 `N`，相应计算 `N-3`、`N-1`，禁止删除原有验证条件。

---

### P0-05　数据库验证不能由环境变量直接授权

原方案的 `PRE_MERGE_DB*` 存在即执行，风险过高。

实际有三类物理目标。

| 目标 | 环境变量 | 真实用途 |
|---|---|---|
| 参考库 | `SAND_TEST_SCHEMA_DB_URL` | 逐版本执行 SQL、采集结构、实际 down |
| 集成库 | `SAND_TEST_DB_URL` | 统一迁移铺库及业务集成测试 |
| 迁移演练库 | `SAND_MIGRATION_TEST_DB_URL` | 反复重置结构，执行升级与回退测试 |

尤其 `MigrationRunnerTest.php:996–1015` 会重置 PostgreSQL 的 `public` schema，或逐表删除 MySQL 测试对象。

硬规范如下。

- 三类目标必须通过物理身份核实并隔离。
- 环境变量只提供连接能力，不证明操作授权。
- 明确获准使用的现成测试库才可执行。
- 禁止自动建库、启动数据库、使用开发业务库代替演练库。
- 未获得迁移及破坏性测试授权时，返回 `incomplete`。
- MCP 不接收来自模型的任意数据库连接串或 Shell 命令。

---

### P0-06　编号策略文件被误解为通用发号注册中心

原稿引用「未知 writer 会冻结写入」，将其扩大到了全部新增表。

实查 `H/src/Infra/Id/LegacyIdPolicy.php:225–258,680–723`：

- 运行期明确验证固定的受控表集合。
- `task_run` 维持延期状态。
- 元数据中存在大量未纳入本期存量切换的表。
- 新表写入 `tables` 并不会自动获得雪花发号能力。
- 擅自修改 `controlled_tables` 反而可能导致启动失败。

**定案：编号元数据登记和运行期发号机制分开验证。**

新表按本报告第 5.4 节落实真实 writer。`id-strategy.json` 可作为完整性登记来源，但不得自动改变存量切换政策，也不得把追加 JSON 认定为发号已接通。

---

### P0-07　菜单和权限存在真实漏检

前端并非完全依靠 glob 自动接入。

- `W/src/routes/index.tsx:15–41` 自动收集模块，但缺少 `handle.permission` 的路由可以直接通过权限守卫。
- `W/src/layouts/menuTree.tsx:74–100` 存在手写的 `SYSTEM_MENU_PERMISSIONS`，未知 key 默认可见。
- `H/src/Module/Menu/MenuService.php:82–108` 的系统菜单与插件菜单过滤机制不同。
- `W/src/mocks/handlers/adminMe.ts` 另有模拟权限映射。

这意味着新资源可能出现「菜单看得见、点进去 403」，更严重时可能产生接口与权限树配置不一致。

**一期必须把菜单权限映射纳入施工计划。** 对共享手写文件只输出精确修改指引，交由 AI 补齐并单独验证。

通过条件必须同时包含：

1. 权限树可分配。
2. 菜单按实际权限显隐。
3. 页面直达受保护。
4. 按钮按动作显隐。
5. 后端独立拒绝越权请求。

---

### P0-08　计划摘要不能替代审批

`plan_id = sha256(spec + profile_digest + tool_version)` 不足以证明执行的是用户审阅过的内容。

模型完全可以重新生成一个合法摘要。

必须分别定义：

- `plan_id`：绑定输入、候选结果及前置条件。
- `run_id`：唯一标识一次执行。
- `approval`：由工具调用方或可信本地授权入口确认的执行范围。
- `idempotency_key`：识别重复请求。

沿用已有任务授权，无须逐文件重复确认。超出授权的数据库执行、删除、提交和部署不能通过模型参数自行放行。

---

## 1.3 P1——一期必须完成

| 编号 | 问题 | 定案 |
|---|---|---|
| P1-01 | `GET+POST+PUT+DELETE` 无法识别全部切片 | 按 operation、权限树、handler、仓储、前端引用构建依赖关系，支持缺省动作 |
| P1-02 | 最新样例不一定最合适 | 先看目标能力和依赖闭包，再看完整性、相似度、时间 |
| P1-03 | 真实样例可能本身违反新要求 | 硬规则优先。例如 `PostService::update` 当前 SQL 没有版本条件，禁止照抄 |
| P1-04 | `CRUD-TODO` 注释可能破坏 TSX、SQL、字符串 | 使用独立检查清单，源码内只在语法安全点插入提示 |
| P1-05 | `growth` 只决定编号，无法完全决定业务形态 | 增长表默认游标建议，实际由查询契约决定，日志类资源不得自动开放全 CRUD |
| P1-06 | 字段 Schema 缺少业务约束 | 补 `indexes`、`references`、`delete_mode`、`names` 和明确的动作依赖 |
| P1-07 | `verify_crud` 默认使用最近一次运行 | 强制传 `run_id`，禁止跨分支、跨 worktree 猜测 |
| P1-08 | 正则解析 `pre-merge.sh` 并执行所得命令 | 改为固定命令注册表，脚本差异触发漂移提示 |
| P1-09 | 自动检测即默认可信仓库 | 执行 PHP、Node、Composer 项目代码前验证工作区信任边界 |
| P1-10 | 工具代码未必进入 PHPStan 和 PHPUnit | 给 `T/` 配置独立可执行的分析及测试入口，不能依赖宿主默认扫描 |
| P1-11 | 生成测试骨架不提供业务成功测试 | `SkeletonEmit.php:122–124` 明确生成 `markTestIncomplete()`，另写真实集成夹具 |
| P1-12 | query 类型无法自动覆盖 | 按 `contract/api-conventions.md:102–108` 同步 description、后端校验、前端 Query 类型、mock 和测试 |

---

## 1.4 P2——不阻塞一期，但应纠正表述

- 「两三千行 PHP」没有可靠依据，取消代码行数承诺。
- 「探测一秒」保留为性能目标，须在指定仓库和机器上测冷启动、热启动及 P95。
- 「克隆即用」改为安装仓库已有依赖并完成客户端接入后可用。
- 客户端配置通过 `--print-config` 按需输出，默认不提交 `.mcp.json`。
- 「无网络、不连数据库」仅适用于探测、规划、源码落盘和离线验证。全量测试需要独立的执行环境。
- 插件脚手架与宿主规则存在差异，不能仅凭宿主 SQL 门禁认定所有插件模板均错误。插件模式须按插件自身契约另行验收。

---

## 1.5 PHP 8.4 与前端协同裁定

**维持 PHP 8.4 作为 MCP 主进程，允许调用仓库现有 Node/TypeScript 工具链。**

本次已实地核实：

| 事项 | 结果 |
|---|---|
| PHP 要求 | `server/composer.json` 为 `>=8.4` |
| YAML | 已依赖 `symfony/yaml ^7.4` |
| MCP SDK | `mcp/sdk v0.9.0` |
| SDK 源码引用 | `be71c78bc3bce25f50d6a7e592017b8af6a2120f` |
| 服务端 stdio | 本地同版本、同引用 SDK 存在 `Mcp\Server\Transport\StdioTransport` |
| 前端 | React 19、Semi Design 2.104.0 |
| 包管理器 | `pnpm@12.16.1` |
| Node | 项目规范要求 ≥24 |

因此，Fable 附录 C-1 关于 SDK 是否具备 stdio 的疑问可以消除。协议握手、客户端兼容性和异常退出行为仍需实测。

不建议自行编写简化版 JSON-RPC 回路。SDK 已提供协议实现，降级自研会增加协商、通知、取消请求及错误处理的维护负担。

推荐职责划分：

| PHP | Node/TypeScript |
|---|---|
| MCP 协议、探针、规格、SQL、契约、事务、门禁编排 | TS/TSX 语法定位、类型检查、前端测试与构建 |

无须额外建立一套 npm 依赖树。Node 辅助程序应明确从 `admin-web` 的依赖上下文加载 TypeScript，禁止假设 `tools/` 下能直接解析所有前端包。

---

## 1.6 对 R-2/R-6 冲突的完整核对

原稿所谓「五处文字」实际列出了六个文件，还遗漏了历史裁定、同步机制和部分交付规则。

| 文件 | 实际影响 | 建议 |
|---|---|---|
| `.agents/skills/sandadmin1x-backend/SKILL.md:30` | R-2，明确禁止命令行生成器 | 需要有界例外 |
| `.agents/skills/sandadmin1x-backend/references/backend-structure.md:35` | 内核及 CLI 脚手架禁令 | 明确内核禁令继续有效 |
| `.agents/skills/sandadmin1x-ai-loop/references/mcp.md:110–113` | R-6，禁止生成且要求复用 U-3 | 明确仓库级 stdio 例外 |
| `.agents/skills/sandadmin1x-frontend/SKILL.md:55` | 禁止生成器页面和接口 | 保留 |
| `H/docs/mcp-dev.md:144` | 运行期开发 MCP 不做生成 | 保留 |
| `tools/contract-设计.md:15–16` | 机械生成器不生成业务代码 | 保留 |
| `.agents/skills/COVERAGE.md:28,217–218` | R-6、规矩 8、A5、历史脚手架裁定 | 增补新决议 |
| `.agents/skills/sandadmin1x-ai-loop/references/delivery-loop.md:36–47` | R-2 契约派生边界 | 保留并交叉引用 |
| `.agents/skills/sandadmin1x-frontend/references/conventions.md:52` | 前端契约生成边界 | 保留 |
| `.agents/skills/LEGACY-ABSORBED.md:5` | 四套共享 Skill 同步约束 | 必须遵守 |
| `tools/skill-sync.sh` | 上游 SHA-256 比对，`--pull` 使用 `rsync --delete` | 禁止单独修改同步副本 |
| `.agents/skills/sandadmin1x-ai-loop/references/ai-blind-test.md` | 项目说明及工具变化触发独立盲测 | 纳入验收 |

**重要裁定：不能直接改四个同步 Skill 目录，再期待仓库规则自然保持一致。**

建议采用第 6.1 节的项目级例外方案，避免本次变更扩散至其他共享项目。

---

# 二、补全第 5 节：安全、幂等、并发与回滚硬边界

## 5.1 路径白名单与防逃逸

### 5.1.1 固定写入范围

以下是 CRUD MCP 运行期的写权限。工具开发阶段修改自身源码与本表权限分开管理。

| 路径 | 允许操作 |
|---|---|
| `contract/openapi.yaml` | 结构化新增 |
| `H/database/id-strategy.json` | 受限元数据新增 |
| `M/<新版本>_<名称>.sql`、对应 down | 仅新建 |
| `M/mysql/<同名文件>` | 仅新建 |
| `H/src/Module/<新模块>/**` | 仅新建 |
| `H/src/Http/<新控制器>.php` | 仅新建 |
| `H/tests/{Unit,Integration}/Module/<新模块>/**` | 仅新建 |
| `W/src/api/v1/<新资源>.ts` | 仅新建 |
| `W/src/pages/<已解析区域>/<新资源>/**` | 仅新建 |
| `W/src/routes/modules/<新资源>.tsx` | 仅新建 |
| `W/src/i18n/locales/zh-CN/<新资源>.ts` | 仅新建 |
| `W/src/mocks/handlers/<新资源>.ts` | 仅新建 |
| 第 1.2 节列出的宿主生成物 | 仅安装构建器确定产出的候选 |
| 两份 `schema-contract.json` | 独立的参考库证据阶段受控安装 |

路径还必须属于本次计划逐文件清单。允许目录不代表允许修改其中任何已有文件。

**无条件禁写：**

```text
.git/**
.github/**
.agents/**
tools/**
**/vendor/**
**/node_modules/**
**/.env*
**/secrets/**
server/plugin/<其他插件>/**
所有既有迁移
所有未经计划声明的文件
```

事务日志使用独立的私有状态目录，该目录不参与源码白名单，不进入提交和发布包。

### 5.1.2 路径验证算法

1. 由可信启动入口固定仓库根，调用 `realpath()` 获取真实路径。
2. 输入仅接受规范化的仓内相对路径。
3. 拒绝绝对路径、空段、`.`、`..`、NUL、控制字符、反斜杠、流包装器及异常 Unicode 文件名。
4. 对已有路径逐级 `lstat()`，任何软链接、特殊设备、异常硬链接立即拒绝。
5. 对尚未创建的文件验证最近已存在父目录，逐层创建后重新校验。
6. 根目录比较必须包含目录分隔符，避免 `/repo-other` 被误认为 `/repo`。
7. 检查大小写折叠与 Unicode 规范化后的路径碰撞。
8. 写入前重新核对父目录及目标文件的设备号、inode、类型与摘要。

`realpath()` 单独使用无法阻止校验与写入之间的目录替换。

高标准写入后端应使用基于目录文件描述符的 `openat`、`O_NOFOLLOW`、排他创建及相对目录重命名能力。PHP 原生能力不足时，可复用项目已需的 Python 3 标准库实现一个固定协议、固定操作集的文件辅助程序。平台不支持必要保护时关闭写能力。

不宣称能够抵御同 UID 恶意进程对整个开发环境的控制。

---

## 5.2 计划、幂等与并发

### 5.2.1 冻结计划指纹

修订原稿的 `plan_id`。

```text
plan_id = SHA256(canonical_json({
    schema_version,
    tool_version,
    repository_identity,
    worktree_identity,
    branch,
    head,
    normalized_spec,
    rules_digest,
    profile_digest,
    exemplar_digests,
    contract_input_digests,
    migration_inventory_digest,
    generated_before_digests,
    candidate_after_digests,
    approved_operations
}))
```

要求：

- 每个对象按键排序，具有业务顺序的数组保留原顺序。
- 摘要按文件原始字节计算。
- 候选内容包含确定层、草稿层、生成层及预计删除清单。
- 路由入口、插件片段、生成器源码和依赖锁文件纳入读取集合。
- 不把时间戳、随机运行号、耗时放进计划摘要。

### 5.2.2 工作区前置条件

`apply_crud` 在执行前必须完成：

1. 确认当前为允许的开发分支。
2. 检查 `HEAD`、索引、工作树、未跟踪文件和冲突状态。
3. 确认没有 merge、rebase、cherry-pick 等未完成状态。
4. 目标文件、样例文件、契约源、迁移目录和生成物基线无未授权变化。
5. 已有无关改动建立基线，允许保留，禁止触碰。
6. 直接检查目标物理路径，不能依赖 Git 忽略状态判断是否空闲。
7. 复算完整计划摘要，任何不同返回 `PLAN_STALE`。

默认建议从干净工作区执行。无关脏文件仅在能够证明隔离时允许继续。

### 5.2.3 并发规则

- 同一仓库使用基于 Git common directory 身份派生的写锁。
- `apply_crud`、`rollback_crud`、结构清单安装串行。
- `inspect_project`、`plan_crud` 可以并行，写入时必须重新校验。
- 锁使用操作系统释放型文件锁，记录 PID、起始时间、worktree 和 `run_id`。
- 禁止仅根据 PID 或锁文件时间删除锁。
- 没有锁立即返回 `WORKSPACE_BUSY`，不无限等待。
- 不同云端工作副本无法依靠本地锁避免迁移撞号，最终通过统一合并基线重新规划。

幂等判定顺序：

| 状态 | 行为 |
|---|---|
| 同计划已落盘且全部结果一致 | 返回原 `run_id`，零写入 |
| 同计划已落盘但草稿已被修改 | 返回 `APPLIED_EDITED`，保留修改 |
| 同一幂等键对应不同计划 | `IDEMPOTENCY_CONFLICT` |
| 其他计划已占用迁移号或资源名 | `PLAN_STALE` |
| 存在未完成事务 | 先进入恢复流程 |
| 相同规格、部分文件异常缺失 | `PARTIAL_STATE`，禁止自动补写 |

特别注意，重复请求必须先查已完成的运行记录，再进行新计划过期判断。否则首次落盘本身就会使原计划失效。

---

## 5.3 事务落盘与崩溃恢复

### 5.3.1 Run Manifest

建议最小结构如下。

```json
{
  "format_version": 1,
  "run_id": "uuid",
  "plan_id": "sha256:...",
  "idempotency_key": "uuid",
  "repository_id": "sha256:...",
  "worktree_id": "sha256:...",
  "branch": "feat/system-mcp-server",
  "head": "git-commit-sha",
  "spec_sha256": "...",
  "approval_ref": "local-approval-reference",
  "state": "prepared",
  "files": [
    {
      "path": "contract/openapi.yaml",
      "layer": "exact",
      "op": "patch",
      "before": {
        "exists": true,
        "sha256": "...",
        "mode": "0644",
        "snapshot": "before/0001"
      },
      "after": {
        "exists": true,
        "sha256": "...",
        "mode": "0644",
        "snapshot": "after/0001"
      },
      "state": "prepared"
    }
  ],
  "created_directories": [],
  "db_effects": [],
  "verification": [],
  "created_at": "ISO-8601",
  "updated_at": "ISO-8601"
}
```

私有存储权限限定为当前用户。业务源码快照只保留回滚所需内容，不保存 `.env`、凭据、数据库 URL、完整请求载荷。

### 5.3.2 状态机

```text
prepared
    ↓
applying ──────→ rolling_back ──→ rolled_back
    ↓                  ↓
applied          recovery_required
    ↓
verified
    ↓
finalized
```

`verified` 不代表已提交，`finalized` 表示该次运行不再允许自动源码回滚。

### 5.3.3 落盘协议

1. 获取写锁，复核计划、工作区、磁盘及文件权限。
2. 在隔离候选树生成全部文件，完成可离线执行的预检。
3. 保存全部 before/after 快照及摘要。
4. 将完整 manifest 写入持久化日志，确认落盘后进入 `applying`。
5. 每个文件采用同目录排他创建临时文件、完整写入、同步、原子替换。
6. 目标为新文件时必须保证不存在，不能覆盖并发创建者。
7. 每完成一个文件，更新并持久化该文件状态。
8. 全部完成后复核摘要及写入清单，执行只读契约检查。
9. 成功标记 `applied`，失败按逆序补偿。

文件和目录的持久化同步能力须在目标平台验证。

**这是带日志和补偿恢复的多文件事务。** 普通文件系统不提供跨多个目录、多个文件的瞬时原子提交，因此不能承诺其他进程永远看不到中间状态。要求完全隔离时使用独立开发 worktree 作为交付候选。

### 5.3.4 崩溃恢复

启动时扫描本工作区未结束的事务，持锁核对每个文件。

| 当前摘要 | 处理 |
|---|---|
| 等于 before | 尚未写入或已经恢复 |
| 等于 after | 本次写入成功，可安全补偿 |
| before 不存在，当前也不存在 | 无须处理 |
| 不等于 before 和 after | 外部修改，停止自动恢复 |
| 快照损坏、缺失 | `RECOVERY_REQUIRED` |

恢复必须覆盖「文件已经替换、日志还没更新」这一崩溃窗口，不能只相信 manifest 里的操作状态。

### 5.3.5 `rollback_crud` 修订

**删除原稿的 `discard_edits: true` 能力。**

```json
{
  "run_id": "uuid",
  "expected_plan_id": "sha256:...",
  "dry_run": true
}
```

执行规则：

- 只能回滚当前工作区、当前分支、未提交的目标运行。
- 执行前一次性检查所有文件，存在任何手写改动即整体拒绝。
- 新建文件仅在当前摘要严格等于 after 时允许删除。
- 修改过的共享文件仅在当前摘要严格等于 after 时恢复 before。
- 后续运行依赖该运行时返回 `DEPENDENT_RUN_EXISTS`。
- 重复回滚已经恢复的运行，返回 `already_rolled_back`。
- 创建的目录只允许在本次拥有且为空时清理。
- 已提交或已发布迁移不进入自动源码回滚。
- 有数据库执行事实时须返回数据库处理状态，禁止自动执行 down。

若希望保留业务修改同时撤销生成结果，工具只输出冲突说明和可审阅补丁。

---

## 5.4 双库与编号规则硬拦截

### 5.4.1 类型映射定案

以下映射是建议冻结的一期规格。既有表与引用列始终以实际 DDL 为准。

| 规格类型 | PostgreSQL 15/17 | MySQL 8.4 | API / TS |
|---|---|---|---|
| `id` bounded | `integer GENERATED BY DEFAULT AS IDENTITY` | `int unsigned AUTO_INCREMENT` | `string` |
| `id` unbounded | `bigint NOT NULL` | `bigint NOT NULL` | `string` |
| `string(n)` | `varchar(n)` | `varchar(n)` | `string` |
| `text` | `text` | `text` | `string` |
| `int` | `integer` | `int` | `number` |
| `sort` | `integer` | `int` | `number` |
| `bigint` | `bigint` | `bigint` | `string` |
| `decimal(p,s)` | `numeric(p,s)` | `decimal(p,s)` | 十进制 `string` |
| `bool` | `boolean` | `tinyint(1)` + CHECK | `boolean` |
| `datetime` | `timestamptz(0)` | `datetime(0)` | ISO 8601 `string` |
| `date` | `date` | `date` | `YYYY-MM-DD` |
| `json` | `jsonb` | `json` | 明确 JSON 类型 |
| `enum` | `varchar(32)` + CHECK | `varchar(32)` + CHECK | 字符串联合类型 |
| `status` | `smallint` + CHECK | `tinyint` + CHECK | `enabled/disabled` |
| `ref:<resource>` | 复制实际目标主键物理类型 | 复制实际目标主键物理类型及符号 | `string` |
| `version` | `integer NOT NULL DEFAULT 1` | 同左 | 正整数 |
| `created_by` / `updated_by` | `bigint` | signed `bigint` | `string \| null` |
| `create_time` / `update_time` | `timestamptz(0) NOT NULL` | `datetime(0) NOT NULL` | ISO 8601 `string` |
| `delete_time` | `timestamptz(0) NULL` | `datetime(0) NULL` | `string \| null` |

补充硬规则：

- `decimal` 限制 `1 ≤ p ≤ 65`、`0 ≤ s ≤ min(p,30)`，禁止浮点默认值造成精度漂移。
- `string(n)` 校验行宽、字符集、索引字节预算，禁止静默截断。
- `text`、`json` 默认禁止直接唯一索引。
- `enum` 必须定义非空、无重复、合法的小写蛇形值，默认值必须在集合中。
- `bool` 的 MySQL 约束限定为 `0/1`。
- `status` 限定 `1/2`，仅有启停业务语义时添加。
- `version >= 1` 必须有数据库约束。
- 时间统一按 UTC 写入和解析，数据库会话时区明确。
- `required`、`nullable`、`default` 三者必须一致。
- 保留列、重复字段、SQL 保留字、错误的命名和超长标识符均在计划阶段拦截。
- MySQL 沿用宿主的 InnoDB、utf8mb4 和已验证排序规则，显式核对跨库唯一性语义。

### 5.4.2 `growth` 策略

| 项目 | `bounded` | `unbounded` |
|---|---|---|
| 编号 | 数据库自增 | 应用层雪花 |
| 建议 metadata physical_key | `int_auto_increment` | `snowflake_bigint` |
| write_strategy | `database_auto_increment` | `application_snowflake` |
| target_strategy | 同写入策略 | 同写入策略 |
| 创建 SQL | 省略 `id` | 显式写入 `id` |
| 真实实现 | `SqlDialect::insertAndReturn()` | 经宿主已有发号服务调用 `SnowflakeRuntime::next()` |
| 列表 | 默认 offset | 默认建议 cursor |
| API 编号 | 字符串 | 字符串 |

必须同时验证 DDL、实际 writer、元数据、API 类型及真实插入行为。

`id-strategy.json` 如登记新增表，只允许新增 `tables.<新表>`，完整填写 `physical_key`、`write_strategy`、`target_strategy`、`writers`、`cutover_gate`。确保 writer 指向实际存在的方法，禁止把测试表的 `test_table_only` 直接复制到生产表。

禁止修改 `controlled_tables`、`deferred_tables` 和既有 writer。

### 5.4.3 新 bounded 主键的真实冲突

这是需要特别记录的源码与规范偏差。

`.agents/skills/sandadmin1x-backend/references/database.md` 明确规定新可预见表 PG 用 `int identity`、MySQL 用 `int unsigned AUTO_INCREMENT`。

但 `tools/check-db-schema.php:230–289,740–762` 在跨库外键比较中保留 signed/unsigned 信息。

因此：

- 不参与外键的新 bounded 主键可按现行规范生成。
- 新 bounded 主键作为外键目标时，可能触发 `CROSS_FK_TYPE_MISMATCH`。
- 宿主现存用户等表实际使用 signed bigint，审计引用必须匹配。
- 禁止自动放宽门禁或擅自改存量主键。

**一期遇到这一冲突直接返回 `FK_DIALECT_TYPE_CONFLICT`。** 后续通过独立的双库编号一致性修订解决。首单选择无该类被引用关系的资源，不必额外扩大一期范围。

### 5.4.4 迁移及索引

基线的最高迁移号为 `0040`，最新迁移头为 `1.1.0`。实际执行时必须重新读取。

```text
M/0041_create_mcp_server.sql
M/0041_create_mcp_server.down.sql
M/mysql/0041_create_mcp_server.sql
M/mysql/0041_create_mcp_server.down.sql

M/0042_add_mcp_server_name_index.sql
M/0042_add_mcp_server_name_index.down.sql
M/mysql/0042_add_mcp_server_name_index.sql
M/mysql/0042_add_mcp_server_name_index.down.sql
```

以上仅为该基线上的示意序号。

硬规则：

- PG 与 MySQL 文件完全同名、序号连续。
- 新版本每方向一个结构单元。
- 建表允许内联本表约束，额外 `CREATE INDEX` 独立占号。
- up/down 均含合法迁移版本和兼容标记。
- `release_version` 取已确认的目标发行版，禁止机械复制最近版本或自行升版。
- 禁止 `IF NOT EXISTS`、直接 rename、内嵌回填 DML、事务控制、`CREATE INDEX CONCURRENTLY`。
- 禁止修改任何已存在迁移；`0001–0007` 另有冻结摘要门禁。
- 命名使用 `pk_`、`uk_`、`ix_`、`fk_`、`ck_` 加完整表名，跨库统一限制在 63 字节内。
- 明确建表、字段、索引及约束用途。
- 涉及既有表扩展时纳入 `tools/check-db-change.php` 的在线变更预检。

依据 `H/database/README.md`，普通路径超过 100 万行或 100 亿字节、规模未知、权限不足、目标未验证时阻断，进入独立在线变更设计。

### 5.4.5 外键、软删与唯一性

- 外键必须解析到已存在、完整唯一的目标键。
- 类型、宽度、符号、字符集及排序规则逐库匹配。
- `ON DELETE SET NULL` 必须允许 NULL。
- 默认不生成级联删除。
- 分区表两库均禁止物理外键。
- 查不到明确目标时拒绝生成，禁止猜测。
- 软删资源查询、更新、删除均必须包含有效行条件。
- `created_by`、`updated_by` 使用实际用户主键类型，不从新资源主键推导。

软删唯一策略必须明确选定。

| 业务要求 | PG | MySQL |
|---|---|---|
| 删除后仍占用名称 | 普通唯一约束 | 普通唯一约束 |
| 删除后允许复用 | 未删除行部分唯一索引 | 基于 `CASE WHEN delete_time IS NULL THEN ... ELSE NULL END` 的函数唯一索引 |

两种库的在用唯一写法均有宿主 `0001_baseline_1_0_0.sql` 实例。

禁止用 `UNIQUE(name, delete_time)` 实现未删除记录唯一。可空列会导致该设计无法保证预期唯一性。

### 5.4.6 乐观锁、幂等与审计

所有可编辑资源强制使用 `version`。

```sql
UPDATE sand_system_mcp_server
SET name = :name,
    version = version + 1,
    update_time = :update_time,
    updated_by = :actor
WHERE id = :id
  AND version = :version
  AND delete_time IS NULL;
```

- 更新、软删均要求版本条件。
- 受影响行数为零时，结合授权范围内的读取区分未找到与版本冲突。
- 过期版本返回 `409 STALE_VERSION`。
- 删除沿用契约的 `If-Match` 语义，格式错误返回 422。
- 非 GET 写请求支持 `Idempotency-Key`，同键同请求重放，同键异体返回 `409 IDEMPOTENCY_KEY_REUSED`。
- 幂等留存沿用当前契约，至少 72 小时，当前默认 96 小时。
- 数据变更、必要审计及幂等落账保持事务一致。
- 鉴权和数据范围检查不能只存在于页面。

---

## 5.5 `kind: extend` 二次增量边界

一期允许自动执行的变化：

| 变化 | 自动处理 |
|---|---|
| 新增可空字段 | 新增双库迁移 |
| 新增具有安全默认值的字段 | 通过预检后新增迁移 |
| 新增普通索引 | 独立双库迁移 |
| 新增不冲突的错误码 | 结构化追加 |
| 新增独立动作 | 完整检查权限、handler 及路由后追加契约 |
| 已有控制器、Service、Repository | 仅给修改指引 |
| 已有 TS 类型、页面、表单、mock、测试 | 仅给修改指引 |
| 已有字段改名、删除、缩窄、改变类型 | 阻断 |
| 主键策略更换、软硬删除切换 | 阻断 |
| 已发布迁移修订 | 永久禁止 |

增量模式必须明确区分三种状态。

```text
不存在资源                 → create
存在且规格完全一致         → noop
存在且只有可证明的新增变化 → extend
不能证明现状或存在语义变化 → blocked
```

不能仅凭表名存在就自动认定为可安全扩展。必须结合已应用迁移序列、当前契约、实际仓储写入字段及已有代码确认资源身份。

**验收红线：任何人工编辑过的业务文件，在 `apply_crud(kind=extend)` 前后 SHA-256 必须相同。**

---

## 5.6 `verify_crud` 的最终状态机

建议保留 `quick/full` 输入，将输出扩展为独立阶段。

| 阶段 | 验证内容 |
|---|---|
| integrity | 路径、清单、摘要、无越界及残留样例依赖 |
| source | PHP/TS 语法、命名、类型、权限、契约 |
| unit | 工具自身测试、新模块单测、前端测试 |
| build | 契约一致性、前端生产构建、发布剔除 |
| reference | PG15/17、MySQL8.4 参考结构清单证据 |
| migration | 升级、回退、再升级 |
| integration | 三库真实业务测试 |
| browser | 实际页面、权限、请求与持久化行为 |

判定优先级：

```text
任一已执行的必要检查失败         → failed
尚有必要检查未执行或证据已过期   → incomplete
全部必要检查通过且绑定同一候选   → passed
```

`quick` 可以返回 `quick_passed=true`，对于涉及迁移的候选，总结论仍为 `incomplete`。

### 离线检查

至少覆盖：

```text
php -l <所有候选 PHP>
php tools/contract-build --check
php tools/check-db-schema.php --format=json
php tools/check-route-permission.php
php tools/check-module-tests.php --json
php tools/typephp_check.php
php tools/check-dev-refs.php
python3 tools/naming_check.py sql ...
python3 tools/naming_check.py code ...
python3 tools/naming_check.py notes ...
python3 tools/naming_check.py terms tools/naming-terms.tsv ...
```

前端在 `admin-web/` 执行：

```text
pnpm typecheck
pnpm lint
pnpm test
pnpm build
```

再执行受控的 `tools/pre-merge.sh --fast` 与工具独立测试。

注意该脚本会执行 `pnpm install --frozen-lockfile`，命名检查部分使用 `BASE...HEAD`。未提交候选必须另行检查，不能依赖快档覆盖所有工作树差异。

### 连库检查

先在已授权的隔离参考库生成候选。以 `server/` 为工作目录，预先安全注入 `APP_ENV=test` 和 `SAND_TEST_SCHEMA_DB_URL`。

```bash
php plugin/sandadmin/tests/Integration/Infra/Migration/build-reference-schema-contract.php
```

该程序输出候选 JSON 到 stdout，不会自动修改仓库。

必须按以下顺序完成：

1. PG15、PG17、MySQL8.4 分别以干净参考库生成候选。
2. PG15 与 PG17 输出必须逐字节一致。
3. 形成 PG、MySQL 两份正式结构清单候选。
4. 对新增清单差异复核，并通过受控事务纳入候选。
5. 更新候选摘要，使旧验证结果失效。
6. 使用独立干净库复核清单字节一致性。
7. 使用统一迁移执行器完成集成库铺库。
8. 专用演练库执行升级、回退、再升级。
9. 三套目标分别执行完整检查和真实业务集成。
10. 核实实际运行测试数量，禁止以全跳过、未完成用例冒充通过。

`verify_crud` 本身不得偷偷写回源码。结构清单安装沿用现有 `plan_crud → apply_crud`，增加内部 `phase: schema_finalize`，仅接受绑定原运行的可信参考库候选。

---

## 5.7 设计高标准清单覆盖

Fable 的 F1–F22 是功能清单，尚未回答仓库要求的 54 项设计清单。以下作为本设计的适用性补充，同范围宿主能力沿用原有基线。

| 编号 | 本方案回答 |
|---|---|
| D1、D2、D3 | 生成业务沿用宿主读写分离、连接预算、分区边界。工具不新建连接池或分片层 |
| D4、D5、D6 | 编号、业务事务、慢查询和在线 DDL 按 5.4 执行 |
| H1、H2、H3、H4、H5 | 本地 stdio 无集群、共享会话和 HTTP 健康端点需求。崩溃恢复及有序停机由事务日志承担；业务继续沿用宿主 |
| A1、A2、A3 | 一期无异步任务队列，失败显式返回、有限重试、未恢复事务持久化。未来批量生成需增加任务调度与死信处理 |
| A4、A5 | 计划幂等、执行幂等、仓库级互斥锁及摘要复核 |
| A6、A7、A8 | 单进程 stdio，单写者，读取有界，繁忙拒绝，探针及规划延迟须实测 |
| C1、C2、C3 | 一期不缓存探测结果，避免失效错误。若性能不足，后续增加按内容摘要索引的缓存 |
| T1、T2、T3 | 请求体、文件数、并发、子进程时间及输出均设上限；门禁失败隔离，禁止无限重试 |
| S1、S2 | 工作区文件必须本地处理，无对象存储或 CDN 需求 |
| X1、X2、X3、X4、X5 | 本地授权、业务 RBAC、双层审计、凭据隔离、日志脱敏、私有快照和最小留存 |
| O1、O2、O3、O4 | `run_id` 贯穿，逐阶段记录耗时、结果、失败位置；无必要接入常驻指标服务 |
| M1、M2 | before 快照及崩溃恢复；本地工具不承担跨地域容灾 |
| M3、M4、M5 | 兼容迁移、源码回滚、生产制品切换和大表预检严格分离 |
| E1、E2、E3 | 宿主单租户边界、插件只探测、前端与错误文案按现有 i18n 接入 |
| Q1、Q2、Q3 | 性能基线、并发与故障注入、全量契约及生成物一致性测试 |
| P1、P2 | 测探测与规划耗时分位、峰值内存及文件数量，须一期实测定基线 |
| P3、P4 | 本地工具无 AI 流式业务及在线滚动部署职责，宿主原有目标不变 |
| P5、P6 | 强制终止后可恢复、重复调用无跨请求状态污染、长会话内存检查 |
| G1 | 仅允许固定类型的项目规则覆盖；不引入密钥、动态命令或远程配置中心 |

本工具不增加 Workerman 进程、协程、WebSocket 服务或生产配置，宿主现有吞吐、延迟、横向扩展、故障恢复、可观测和配置管理目标不降级。工具性能与线上 Webman 的 Go/Java 对标基准分开测量。

---

# 三、补全第 6 节：一期施工包拆分与狗食自举验收

## 6.1 前置 0 号提交——人审规则修订

建议分支：

```text
chore/crud-mcp-development-boundary
```

建议提交标题：

```text
docs: define repository-local CRUD MCP development exception
```

### 最小文件边界

| 文件 | 修改意图 |
|---|---|
| `AGENTS.md` | 新增项目级 CRUD MCP 规则入口、明确例外优先级及边界 |
| `.agents/skills/LEGACY-ABSORBED.md` | 追加项目级有界例外，逐项引用 R-2、R-6、规矩 8/A5 |
| `.agents/skills/COVERAGE.md` | 更新决议追溯，保留历史禁令及旧脚手架废弃记录 |
| `.agents/skills/sandadmin1x-crud-mcp/SKILL.md` | 新增项目专属开发规则入口，明确五工具、适用条件、禁止事项和验收要求 |

推荐使用以下核心条文。

> 经人审批准，SandAdmin 1.x 仓库允许在 `tools/crud-mcp/` 提供仅供本地开发使用的项目感知型 CRUD MCP。该工具采用 stdio，只在已授权的源码工作区内进行项目探测、变更规划、受限源码生成、验证与未提交变更恢复。
>
> 本例外仅适用于上述工具及其明确列出的操作。R-2 关于其他业务代码生成器的禁令继续有效。R-6 继续约束框架运行期 MCP，禁止通过运行实例生成源码。
>
> 禁止将本工具注册为后台接口、生产 MCP 工具、插件运行期能力或发布制品。禁止绕过分支、权限、门禁、人工审查及数据库操作授权。

通过这个项目级例外，四套同步 Skill 可保持原样。若决定修改共享规则，则必须作为独立授权目标同步上游和仓库副本，完成 `tools/skill-sync.sh` 比对。

**0 号提交的通过条件：**

- 新旧条款不存在无法判定优先级的冲突。
- 原有 Web 生成器、运行期生成及生产包禁令仍成立。
- 不修改任何业务源码、契约、迁移或 CI 豁免。
- 按项目自描述规则开展独立盲测。

### 6.1.1 并行施工前的技术冻结提交

0 号合入后，另由集成负责人完成一次共享基础冻结，防止三包各写一套协议。

限定文件：

```text
T/schema/*.schema.json
T/src/Contract/*.php
T/tests/fixtures/shared/**
T/tests/bootstrap.php
T/phpunit.xml.dist
T/phpstan.neon.dist
H/tests/Unit/Infra/Migration/MysqlMigrationPairingTest.php
H/tests/Integration/Infra/Migration/MigrationRunnerTest.php
```

负责冻结五工具协议、数据对象、错误码、测试夹具、工具独立分析入口，以及前述迁移版本测试适配。

此提交需要人审，不得弱化历史断言或新增豁免。

将其完整提交 SHA 记为 `BASE_CRUD_V1`。三个云端包只能从这个相同提交分支。

---

## 6.2 三个零文件冲突的 Free SWE-2 任务包

### 公共冻结契约

```text
ProjectProbe.inspect(root) → ProjectProfile
CrudPlanner.plan(profile, spec) → CandidatePlan
CandidateBuilder.build(plan) → CandidateTree
Transaction.apply(candidate, approval) → RunManifest
Transaction.rollback(run_id, dry_run) → RollbackResult
Verifier.verify(run_id, level) → VerificationReport
```

`CandidatePlan` 至少包含：

```text
plan_id / kind / phase / state
normalized_spec / derived / assumptions / violations
read_set / write_set / input_digests
exact_changes / draft_changes / generated_changes
manual_edits / required_evidence / pending_db_steps
```

所有包共用的禁止事项：

- 禁止修改冻结接口、其他包文件、真实业务契约及迁移。
- 禁止擅自建库、启停服务、改变 CI 判定或增加依赖。
- 测试仅使用自身夹具和授权隔离环境。
- 使用 CLI，保留原生命令反馈、退出码和耗时。
- 遇到契约缺口，报告具体接口和最小失败用例，由集成负责人统一处理。

### 任务包 A——项目探针、规格与候选生成

**可直接派发：**

```text
任务 A：实现 SandAdmin 1.x 项目感知型 CRUD 规划与候选生成。

基线：BASE_CRUD_V1 对应的完整提交 SHA。
分支：feat/crud-mcp-planner。

只允许修改：
tools/crud-mcp/src/Probe/**
tools/crud-mcp/src/Plan/**
tools/crud-mcp/src/Emit/**
tools/crud-mcp/node/**
tools/crud-mcp/tests/Probe/**
tools/crud-mcp/tests/Plan/**
tools/crud-mcp/tests/Emit/**
tools/crud-mcp/tests/fixtures/planner/**

实现：
1. 从真实宿主契约、迁移、编号策略和前端收集点建立 ProjectProfile。
2. 按冻结输入 Schema 归一化资源、字段、名称、增长及动作。
3. 构建显式 NameMap、样例切片依赖关系和硬拦截。
4. 生成双库 up/down SQL、结构化契约变更、受限编号元数据。
5. PHP 使用 token 定位，TS/TSX 使用已有 TypeScript Compiler API。
6. 生成草稿、机器可核对的待完成事项和共享文件修改指引。
7. 支持 create、noop、extend、blocked。
8. 候选内容只返回给冻结接口，不写真实工作树。

验收：
- 覆盖多词、复数、重叠名称、HTTP POST、权限常量碰撞。
- 覆盖公告跨名称路径、岗位 user_count 关联、已有人工代码。
- 覆盖双库全部类型、外键符号冲突、重复迁移和非法默认值。
- 同一输入重复规划得到相同摘要与逐字节相同候选。
- 不允许通过删除断言、关闭 lint 或硬编码真实仓库结果过关。
- 通过该包 PHPUnit、PHPStan、命名检查及 TS 辅助程序测试。
```

**包 A 的完成定义：能够证明计划正确，不能自行落盘。**

---

### 任务包 B——安全边界、事务、恢复与回滚

**可直接派发：**

```text
任务 B：实现 SandAdmin 1.x CRUD MCP 安全文件事务。

基线：BASE_CRUD_V1 对应的完整提交 SHA。
分支：feat/crud-mcp-transaction。

只允许修改：
tools/crud-mcp/src/Tx/**
tools/crud-mcp/src/Security/**
tools/crud-mcp/src/Workspace/**
tools/crud-mcp/bin/fs-guard.py
tools/crud-mcp/tests/Tx/**
tools/crud-mcp/tests/Security/**
tools/crud-mcp/tests/Workspace/**
tools/crud-mcp/tests/fixtures/transaction/**

实现：
1. 可信仓库根、逐文件白名单、禁止路径和路径防逃逸。
2. Git 工作区基线、读取集合、目标集合、写锁和并发检测。
3. 隔离候选树，调用受控的 contract-build 并收集完整文件差异。
4. 禁止未知写入、插件变更、已有迁移变更和未授权删除。
5. 实现持久化 run manifest、before/after 快照、单文件原子替换。
6. 实现部分失败补偿、崩溃恢复、重复执行和重复回滚。
7. 禁止 discard_edits，检测人工修改后整体拒绝破坏性回滚。

验收：
- 表驱动测试覆盖绝对路径、../、软链接、硬链接、大小写碰撞。
- 对每个写入边界注入异常及强制终止，重新启动复核。
- 两个并发执行者只有一个获得写权限。
- 重复 apply 不增加文件、不增加重复迁移。
- 人工改过任一目标文件，rollback 不得删除或覆盖任何文件。
- 所有正常失败能够恢复原字节，无法证明安全时进入
  recovery_required。
- 通过独立 PHPUnit、PHPStan、文件保护辅助程序测试。
```

**包 B 的完成定义：能够证明落盘和恢复边界，不负责推导业务内容。**

---

### 任务包 C——MCP 协议、验收编排及发布隔离

**可直接派发：**

```text
任务 C：实现 SandAdmin 1.x CRUD MCP 协议与验收闭环。

基线：BASE_CRUD_V1 对应的完整提交 SHA。
分支：feat/crud-mcp-rpc-verify。

只允许修改：
tools/crud-mcp/server.php
tools/crud-mcp/src/Rpc/**
tools/crud-mcp/src/Verify/**
tools/crud-mcp/src/Command/**
tools/crud-mcp/tests/Rpc/**
tools/crud-mcp/tests/Verify/**
tools/crud-mcp/tests/Command/**
tools/crud-mcp/tests/fixtures/verifier/**
tools/crud-mcp/README.md
tools/dev-only-paths.txt
tools/check-dev-refs.php

实现：
1. 复用 server/vendor 已有 mcp/sdk v0.9.0 StdioTransport。
2. 注册冻结的五个 MCP 工具，不新增 HTTP 端点。
3. stdout 只允许协议输出，诊断和进度走 stderr。
4. 实现固定 argv 的子进程执行器，安全环境过滤、超时、
   输出上限、取消、退出码及耗时记录。
5. 按冻结契约接入 A、B。开发期使用接口替身，不修改其他包。
6. 实现 quick/full、failed/incomplete/passed 判定及证据绑定。
7. 区分参考库、集成库与可破坏演练库，默认不执行数据库动作。
8. 支持 --selftest、--print-config 和准确的依赖诊断。
9. 登记 rm tools/crud-mcp，补开发符号扫描及发布包零残留验证。

验收：
- 真实 stdio initialize、通知、tools/list、tools/call、
  非法参数、取消及 EOF 测试。
- 五工具返回符合 Schema，异常不会污染标准输出。
- 缺 Node、缺数据库、测试跳过、门禁失败、旧摘要均正确判定。
- 未授权数据库操作调用次数为零。
- 通过 PHPStan、独立 PHPUnit、真实协议进程测试。
- 通过开发引用检查及发布制品剔除复核。
```

**包 C 的完成定义：真实客户端可以调用，缺失条件无法被误报为成功。**

### 6.2.1 并行与合并顺序

```text
0 号规则提交
      ↓
共享接口及迁移测试冻结 BASE_CRUD_V1
      ├── A：探针与候选
      ├── B：事务与恢复
      └── C：协议与验证
              ↓
独立集成分支，按 A → B → C 合入
              ↓
跨包回归 → 狗食自举 → 独立验收
```

三包工作区文件集合互斥。接口不兼容由集成负责人集中修订后重新冻结，禁止各包私改接口。

建议集成分支：

```text
feat/crud-mcp-integration
```

集成必须额外验证工具自身 PHPUnit 和 PHPStan 确实被执行。若需将其接入 `tools/pre-merge.sh` 或 CI，由集成负责人单独提交人审，不交给并行包修改公共门禁。

---

## 6.3 狗食自举验收剧本

### 6.3.1 首单资源选择

**推荐：外部 MCP 服务登记的停用草稿管理。**

具有明确仓库依据：

- `.agents/skills/sandadmin1x-ai-loop/references/mcp.md:115–135` 已规定 `sand_system_mcp_server`。
- 主键已明确为 int 自增。
- 涉及多词资源、枚举、唯一约束、权限、菜单、表单和分页。
- 当前基线未发现对应完整 CRUD 实现。
- 字典和岗位均已存在，适合回归样例，不适合充当新增功能首单。

需要严格限定首单边界。

正式外部 MCP 服务登记还要求拉取工具清单、保存摘要、变化自动停用、统一出网、凭据保护及调用预算。

因此，本次自举只交付**登记草稿的新增、查看、修改、删除**，服务始终停用。不得启用连接、发送网络请求或保存凭据，不能宣称外部 MCP 客户端功能已完成。

### 6.3.2 冻结业务规格

```json
{
  "resource": "mcp_server",
  "title": "外部 MCP 服务",
  "growth": "bounded",
  "fields": [
    {
      "name": "name",
      "type": "string(64)",
      "label": "服务名称",
      "required": true,
      "unique": true,
      "search": "keyword"
    },
    {
      "name": "endpoint",
      "type": "string(512)",
      "label": "服务地址",
      "required": true
    },
    {
      "name": "transport",
      "type": "enum",
      "label": "传输方式",
      "required": true,
      "values": {
        "streamable_http": "Streamable HTTP"
      }
    },
    {
      "name": "status",
      "type": "status",
      "label": "状态",
      "required": true,
      "default": 2
    },
    {
      "name": "remark",
      "type": "string(255)",
      "label": "备注"
    }
  ]
}
```

建议新增业务限制：状态为只读停用，非法启用请求必须由后端拒绝；地址必须是合法 HTTPS 地址，禁止携带明文凭据。地址仅登记，不进行实际连接。

### 6.3.3 第一步：`inspect_project`

```json
{
  "detail": "full"
}
```

| 验收项 | 标准 |
|---|---|
| 宿主识别 | 正确识别 `server/plugin/sandadmin` 与 `admin-web` |
| 契约源 | 唯一定位根 `contract/openapi.yaml` |
| 双库迁移 | 正确识别两目录及下一可用序号 |
| 样例 | 至少识别岗位、公告、AI 供应商三类差异 |
| 风险 | 报告共享文件、旧主键差异、权限菜单及生成物边界 |
| 副作用 | 工作树变化 0，数据库调用 0，业务网络请求 0 |

### 6.3.4 第二步：`plan_crud`

输入冻结规格。

必须推导如下结果：

| 项目 | 预期 |
|---|---|
| 表名 | `sand_system_mcp_server` |
| 主键 | bounded 自增 |
| API | `/api/admin/v1/mcp-servers` |
| 路径参数 | `mcp_server_id` |
| 权限 | `system:mcp-server:index/create/update/delete` |
| 页面 | `/system/mcp-servers` |
| 模块 | `McpServer` |
| 后端结构 | 独立模块，避免扩写 Org 聚合控制器 |
| 前端 | 有分页的列表、查询、表单、权限按钮 |
| 乐观锁 | 强制 |
| 删除 | 软删 |
| 业务限制 | 停用草稿、禁止连接 |
| 数据库证据 | 明确列出两份结构清单及三库验证 |

要求：

- 同一输入连续规划 10 次，计划摘要全部相同。
- 工作树写入 0。
- 未解析的硬约束不得以 `assumptions` 放行。
- 完整输出修改及新增清单，包括所有构建产物和需人工修改的共享文件。
- 人为占用迁移编号后，旧计划执行必须失败。

### 6.3.5 第三步：`apply_crud`

```json
{
  "plan_id": "<已审核计划摘要>",
  "spec": "<原始冻结规格>"
}
```

上例 `spec` 代表完整 JSON 对象，实际调用不得传字符串占位符。

验收：

1. 首次执行只写入计划声明文件。
2. 所有源码和生成物摘要与候选一致。
3. 未声明修改数量为 0。
4. 连续重复执行两次，新增文件数为 0。
5. 不修改现有迁移、插件、工具自身或业务共享文件。
6. 每个文件均有 before/after 证据。
7. 人为在中间写入点注入失败，恢复后文件摘要与初始基线完全相同。

### 6.3.6 第四步：AI 补齐业务实现

AI 根据 `brief` 负责完成：

- `McpServer` 的控制器、仓储、服务、参数验证和异常映射。
- 真实权限判定、写入审计及幂等。
- 名称唯一、停用状态、禁止凭据和禁止连接。
- 乐观锁与软删。
- 列表、查询、分页、表单、i18n、错误处理和 mock。
- `W/src/layouts/menuTree.tsx` 等必要共享映射。
- 单元测试、集成测试及前端交互测试。

验收标准：

- `CRUD-TODO` 残留 0。
- 旧资源表名、权限、关联查询及页面跳转残留 0。
- 未完成施工清单 0。
- 未声明业务外呼 0。
- 测试覆盖正常创建、重复名称、非法地址、越权、过期版本、重复提交和删除。

### 6.3.7 第五步：`verify_crud`

先执行：

```json
{
  "run_id": "<本次运行编号>",
  "level": "quick"
}
```

无数据库环境时，正确结果应为：

```json
{
  "verdict": "incomplete",
  "quick_passed": true,
  "pending_db_steps": [
    "reference_pg15",
    "reference_pg17",
    "reference_mysql84",
    "migration_rehearsal",
    "integration"
  ]
}
```

取得明确测试环境授权后，按第 5.6 节完成清单生成、受控纳入及复验，再执行：

```json
{
  "run_id": "<本次运行编号>",
  "level": "full"
}
```

| 三库检查 | PG15 | PG17 | MySQL8.4 |
|---|---|---|---|
| 全量升级 | 必过 | 必过 | 必过 |
| down 结构还原 | 必过 | 必过 | 必过 |
| 再升级 | 必过 | 必过 | 必过 |
| 结构清单字节一致 | 必过 | 必过 | 必过 |
| 真实 CRUD 集成 | 必过 | 必过 | 必过 |
| 唯一性与乐观锁 | 必过 | 必过 | 必过 |
| 审计与幂等 | 必过 | 必过 | 必过 |

三库缺一个，数据库阶段不得通过。

构建过程中产生的 `schema-contract.json` 必须作为正式交付候选进入最终差异，不能留在测试环境临时目录后就宣布完成。

### 6.3.8 第六步：真浏览器验收

当前 `W/playwright.config.ts:16–24` 使用 mock，现有 `menu-smoke.spec.ts` 主要遍历已经返回的菜单。目标菜单不存在时，测试仍可能通过。

必须单独使用关闭 MSW 的真实前后端环境，浏览器从登录入口开始操作，不能只访问已知页面直链。

| 编号 | 实际操作 | 通过条件 |
|---|---|---|
| B01 | 有权限账号登录 | 正常进入后台 |
| B02 | 打开系统菜单 | 外部 MCP 服务入口恰好 1 个 |
| B03 | 点击菜单 | 页面正常，真实接口响应成功 |
| B04 | 新建合法服务草稿 | 保存成功，刷新后仍存在 |
| B05 | 创建重复名称 | 明确提示，记录数量不增加 |
| B06 | 输入非法地址或含凭据地址 | 拒绝保存 |
| B07 | 搜索、分页、清除筛选 | 数据及查询状态正确 |
| B08 | 修改备注后刷新 | 新值持久化，版本递增 |
| B09 | 两个页面同时编辑 | 后提交旧版本返回 409 |
| B10 | 重复提交相同请求 | 只创建一条记录 |
| B11 | 尝试启用服务 | UI 无可用入口，直接 API 请求也被拒绝 |
| B12 | 删除服务并刷新 | 活跃列表消失，软删状态正确 |
| B13 | 只读账号登录 | 可查看，无新增、修改、删除按钮 |
| B14 | 无权限账号登录 | 菜单隐藏，直接访问页面及接口均被拒绝 |
| B15 | 核对审计 | 业务动作、操作人、请求编号可追溯 |
| B16 | 监测外部连接 | 指向登记地址的实际网络请求为 0 |

**首单浏览器验收要求 16/16 通过。** 同时保留脱敏请求证据、截图、测试数据标识、数据库版本、候选摘要和清理结果。

页面通过仅证明该资源业务路径成立。仓库要求的生产部署和全站人工验收仍作为独立交付条件。

### 6.3.9 第七步：增量与回滚验收

不得只演示成功创建。

**增量测试**

1. 在已完成业务的仓储和页面中保留一段可识别的人工定制。
2. 记录所有业务文件 SHA-256。
3. 增加可空字段 `owner_name`。
4. 调用 `plan_crud`，预期 `kind=extend`。
5. 执行计划，只允许新增迁移及必要契约变更。
6. 人工业务文件摘要变化必须为 0。
7. 再次规划相同规格，不得重复建立字段或迁移。

**回滚测试**

在单独隔离副本上分别执行：

| 场景 | 预期 |
|---|---|
| 刚生成未手改 | 全部恢复原始字节 |
| 已人工修改任一草稿 | 拒绝回滚，所有文件保持原状 |
| 已人工修改契约 | 拒绝回滚 |
| 已经执行过回滚 | 第二次零写入 |
| 已提交 | 拒绝自动源码回滚 |
| 模拟写入中断 | 重启后安全恢复或明确列出冲突 |
| 已有数据库操作 | 不自动执行数据库 down |

### 6.3.10 独立 AI 盲测

必须增加一项与真实 CRUD 自举分开的验收。

仓库 `ai-blind-test.md` 明确禁止盲测题要求新增数据表、迁移、编号规则、门禁或新插件。因此，上面的建表自举不能直接计作项目自描述盲测。

建议在首单完成后，以新增且尚未存在的业务行为作为独立题目，例如：

> 让管理员能够在外部 MCP 服务列表中按传输方式筛选，并在刷新页面后保留筛选条件。

冻结前须重新核对该功能确实不存在。

全新会话只提供规定的项目入口、Skill、已配置工具面及一句话任务，人工实施提示次数为 0，记录测试、最终差异、token 统计和清理结果。

---

## 6.4 一期最终验收定义

| 验收层 | 必须具备的证据 |
|---|---|
| 规则 | 0 号决议生效，共享规则无漂移 |
| 工具 | 五工具通过真实 stdio 协议测试 |
| 规划 | 规格确定性、样例改写、冲突拦截通过 |
| 安全 | 路径逃逸、并发、崩溃恢复、误删保护通过 |
| 静态 | PHPStan、命名、权限、契约、类型、lint 全过 |
| 数据库 | 三库升级、回退、再升级、两份清单、真实集成全过 |
| 前端 | 类型、测试、生产构建及真实浏览器 16/16 |
| 增量 | 人工业务文件被自动覆盖数量为 0 |
| 发布 | 实际发布包不含 CRUD MCP 源码、入口及专属运行引用 |
| 自描述 | 全新 AI 会话盲测通过 |

发布剔除须在 `tools/dev-only-paths.txt` 登记：

```text
rm tools/crud-mcp
```

同步扩充 `tools/check-dev-refs.php` 的专属符号检查，并实际复核正式构建包。不要同时对同一路径设置 `export-ignore` 和强制 `rm`，现行首次剔除逻辑会因目标已经不存在而失败。

完整发布验收以实际制品为准。

---

# 四、给老板拍板的三个关键决策

| 决策 | 推荐批示 |
|---|---|
| **① 是否修订 R-2/R-6？** | **批准项目级有界例外。** 仅允许仓库本地、开发期、stdio 的 CRUD MCP，运行期和网页生成器继续禁止。 |
| **② 一期是否同时支持插件？** | **一期只做宿主。** 插件只探测，待插件目录、迁移契约及真实样例统一后开放写入。 |
| **③ 首单自举选哪个资源？** | **选外部 MCP 服务停用草稿管理。** 验证真实新增 CRUD 全链路，正式启用、工具锁定、凭据和出网另立安全专项。 |

**建议批示原文：**

> 同意以上三项。按 Astra 深审修订版冻结设计，先做人审规则修订和公共契约冻结，再并行三个施工包。安全事务、三库验证、真实浏览器、增量不覆盖和独立盲测全部通过后，方可认定一期完成。

---

## 本轮评审记录

- **已完成**：附件全文审查、指定提交源码只读核对、五个专项独立复核、第 5/6 节定案补全。
- **未执行**：源码修改、分支创建、构建、数据库操作、浏览器测试、提交及部署。
- **限制**：远端最新 HEAD 未核实。SDK stdio 实现已核实存在，实际握手仍待施工验证。本次结果属于设计评审，不构成开发授权或运行验收。
- **耗时**：约 3 分 25 秒完成源码核查及专项复核。

| Agent | 请求配置 | 实际记录 |
|---|---|---|
| 主 Agent | 根任务未单独记录 | `gpt-6.3-astra / high / openai` |
| `astra63high__db` | `gpt-6.3-astra / high` | `gpt-6.3-astra / high / openai` |
| `astra63high__gates` | `gpt-6.3-astra / high` | `gpt-6.3-astra / high / openai` |
| `astra63high__contract` | `gpt-6.3-astra / high` | `gpt-6.3-astra / high / openai` |
| `astra63high__rules` | `gpt-6.3-astra / high` | `gpt-6.3-astra / high / openai` |
| `astra63high__web` | `gpt-6.3-astra / high` | `gpt-6.3-astra / high / openai` |
=== RUN COMPLETE ===
