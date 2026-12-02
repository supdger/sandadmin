# TASK-20261201-01 第一批遗留三项单点页面修正施工单

## 1. 目标与非目标（Scope Guardrails）

- **核心目标**：只改两个既有后台页面的单点体验缺陷，使部门树在非分页前提下有明确的「共 N 条」列表底栏；数据字典右侧未选择选项组的空态在明暗主题下都有页内行动按钮；所有系统自带选项组的「删除选项组」禁用状态都给出明确原因。
- **现状锚点**：
  1. `web/src/pages/org/depts/DeptsPage.tsx` 已用 Semi `Table` 渲染部门树且 `pagination={false}`，但成功非空列表下方没有任何总条数底栏。
  2. `web/src/pages/data/DictPage.tsx` 在已加载出选项组但未选择 `type` 时，右侧只渲染共享 `Empty` 标题「在左边选一个选项组」，描述沿用通用「这里还没有内容」，`Empty` 没有 children 行动区。
  3. 同文件已把非自建选项组的删除项禁用并包了通用 Tooltip「系统或插件在用，不能删除」；本任务不是从零新增禁用，而是把**系统自带**选项组的原因改成明确、可测试的文案，并覆盖全部 `typeSourceKind(type) === 'system'` 的组，不只「用户状态」。
- **明确不做（Out of Scope）**：
  - 不给部门树加分页、页码、每页条数、跳页或前端假分页。
  - 不改后端、数据库、迁移、OpenAPI、权限码、路由、API 封装、mock 数据、登录/鉴权链。
  - 不改 `sandadmin-artd/` 退役前端，不引入第二套 UI 组件库，不升级依赖或 lockfile。
  - 不做「一般 1、2、4」和其余后 10 项；不改 #141，不给 #142–#145 改基线，不 rebase 旧分支。
  - 不做发布、合并、生产包；本施工单本身不含业务实现代码。
  - 不顺手重构部门树拖拽、删除阻断、字典排序、选项删除确认、左栏选项组列表或既有分页选项表格。

## 2. 涉及文件与模块清单（Blast Radius）

业务实现与测试 Blast Radius 控制在 **5 个既有文件**；不允许新增业务文件。`.specs/TASK-20261201-01/` 三份任务包文件是流水线契约文档，不计入业务 Blast Radius；执行层只可在 `02_acceptance.yaml` 回填 `execution_proof`，不得改写门禁断言来迁就实现。

- **允许新增**：无。
- **允许修改**：
  1. `web/src/pages/org/depts/DeptsPage.tsx`：只在部门树成功且非空的结果区增加总条数底栏；不得改查询参数、拖拽、删除、状态切换、权限判断或表格列。
  2. `web/src/pages/org/depts/DeptsPage.test.tsx`：只新增/调整本任务指定的部门树底栏测试。
  3. `web/src/pages/data/DictPage.tsx`：只改右侧未选择选项组空态的 children 行动按钮，以及选项组删除禁用原因的选择逻辑；不得改左栏、选项表格、排序、删除流程、权限码或 API 调用。
  4. `web/src/pages/data/DictPage.test.tsx`：只新增/调整本任务指定的空态按钮与禁用原因测试。
  5. `web/src/i18n/locales/zh-CN/dict.ts`：只新增/调整本任务所需中文文案键；禁止把新文案写死在组件里。
- **禁止触碰（Read-Only）**：
  - `contract/openapi.yaml`、`contract/api-conventions.md`、`server/**`、`tests/**`、`tools/**`、`.github/**`、`sandadmin-artd/**`。
  - `web/src/api/**`、`web/src/mocks/**`、`web/src/components/Empty.tsx`、`web/src/components/ListPagination.tsx`、路由/布局/鉴权相关文件、`web/package.json`、`web/pnpm-lock.yaml`。
  - `web/e2e/menu-smoke.spec.ts` 本任务不修改；它只作为既有冒烟门禁运行。
  - 其他未列明的 `web/src/**` 文件。

## 3. 契约定义（Schema / API / 状态流转）

> 本任务不新增或修改接口。以下字段是前端既有消费契约的执行层核对基线；禁止以本任务名义改动后端的字段、错误码、权限码或信封形状。

- **通用信封**：成功 HTTP 200 且 `{code: "OK", message: "操作成功", data: <业务负载>, request_id: string}`；失败 HTTP 4xx/5xx 且 `{code: <UPPER_SNAKE>, message: <中文提示>, fields?: <字段错误>, request_id: string}`。成功判定只看 `code === "OK"`。
- **输入 / 请求契约**：
  1. `GET /api/admin/v1/depts/tree`，权限 `system:dept:index`；查询参数可含 `keyword?: string`、`status?: "enabled" | "disabled"`。本任务不新增分页参数。
  2. `GET /api/admin/v1/dicts`，权限 `system:dict:index`；查询参数可含 `keyword?: string`。
  3. `GET /api/admin/v1/dicts/{type_id}`，权限 `system:dict:index`；`type_id` 是字符串。
  4. `POST /api/admin/v1/dicts`，权限 `system:dict:create`；只在用户在新建选项组弹窗中真正提交时调用。右侧空态按钮本身只打开弹窗，不得直接发写请求。
- **输出 / 响应契约**：
  1. 部门树：`data.items` 为树形数组。节点字段至少包括 `id: string`、`parent_id: string | null`、`name: string`、`status: "enabled" | "disabled"`、`user_count: number`、`children: Dept[]`；前端继续按字符串处理 `id`。
  2. 选项组列表：`data.items` 为数组。元素字段至少包括 `id: string`、`name: string`、`code: string`、`remark: string | null`、`is_system: boolean`、`item_count: number`、可选 `source?: {kind: "system" | "plugin" | "custom", plugin_label: string | null}`；`source` 缺省时继续按 `is_system` 推导。
  3. 选项组详情：在选项组字段基础上含 `items: DictItem[]`；本任务不改变 `DictItem` 字段或分页接口。
- **边界与异常分支（Edge Cases）**：
  1. 部门树接口失败或暂停 -> 继续渲染既有 `OrgErrorState`，不显示总条数底栏。
  2. 部门树首次加载中 -> 继续渲染既有 loading 表格，不显示总条数底栏。
  3. 部门树成功但无结果 -> 继续渲染既有空态和清空/新建入口；按若依 `total > 0` 才显示底部总数的惯例，本任务不显示「共 0 条」。
  4. 部门树成功且有结果 -> 底栏显示 `共 N 条`；`N` 是当前响应树递归展开计数后的全部节点数，包括过滤时保留下来的必要祖先，且不受手动展开/收起影响。
  5. 字典右侧未选择选项组但左栏无选项组 -> 保持现状不渲染右侧空态，避免和左栏空态重复。
  6. 字典右侧未选择选项组但左栏有选项组 -> 右侧空态显示标题「在左边选一个选项组」；有 `system:dict:create` 权限时，空态内部显示「新建选项组」按钮；无权限时不显示按钮。
  7. 点击右侧空态「新建选项组」 -> 只打开既有 `DictTypeModal` 新建态，不自动提交、不改 URL、不自动选择任何组。
  8. 当前选中组为系统自带 -> 「删除选项组」继续禁用，悬停/聚焦原因必须是「系统自带字典正被系统功能使用，不能删除」。
  9. 当前选中组为插件提供 -> 删除继续禁用；不得误用系统自带专属原因，至少保留既有通用原因「系统或插件在用，不能删除」。
  10. 当前选中组为用户自建 -> 删除入口保持可用，确认弹窗和删除流程不变。

## 4. 架构与编码红线

- 必须遵循 `AGENTS.md`、`.agents/skills/sandadmin1x-frontend/` 与 `.agents/skills/sandadmin1x-ai-loop/`：React 19 + Semi Design 2.104.0 + TypeScript strict；禁止 `any` 逃逸；所有新文案走语言包键；`id` 继续按字符串处理。
- 只用 Semi 组件与主题 Token：`Empty` 的 `children` 可放行动区；`Button` 用 `type="primary"`、`theme="solid"` 这类主题化写法；`Tooltip` 用 `content` 提供禁用原因；禁止写死浅色背景、白色文字或阴影，确保深色模式不产生刺眼白底。
- 部门树底栏可复用与 `ListPagination` 相同的视觉层级（表格下方的次级文字底栏），但**不得**复用会渲染页码/每页条数的 `ListPagination` 或 `Pagination`；Semi `Table` 仍保持 `pagination={false}`。
- 计数必须是客户端对已收到树递归计数，复杂度 O(节点数)，不得额外请求接口，不得在展开/收起、刷新 loading 或拖拽过程中改变计数口径。
- 权限显隐只继续使用既有 `useCan` 结果；无 `system:dict:create` 时不渲染死按钮。
- 禁止修改 mock、接口类型、测试服务端 handler 或既有测试断言来迁就实现；新测试先写，确认旧实现会失败，再写实现。
- 本任务不做生产构建；验证以单元测试、既有 Playwright 冒烟、类型检查、lint、命名检查和契约静态检查为准。
- **循环与时间上限**：执行层最多 **8 轮**。一轮定义为「修改测试/实现 -> 跑失败门禁 -> 根据输出修复」。从执行层开始改文件起最长 **45 分钟**。达到任一上限必须停止，写明卡在哪个 GATE/ASSERT、最后退出码与关键输出；最终状态只能写「通过」「没通过」或「被停」，不得含糊宣布完成。

## 5. 测试先于实现的用例输入与输出（写死，不得放水）

### 5.1 部门树底栏（`DeptsPage.test.tsx`）

| 用例 ID | 输入 | 必须观察到的输出 |
| --- | --- | --- |
| DEPT-T1 | `mock-admin-token`，初始路径 `/system/dept`，当前 mock 出厂部门树 | 树加载后存在且仅存在一个总条数底栏文本 `共 7 条`；部门页内不存在 Semi pagination 控件、页码或每页条数选择器。7 = 沙盒网络、技术部、后端组、前端组、产品部、运营部、客服部。 |
| DEPT-T2 | `mock-admin-token`，初始路径 `/system/dept?keyword=沙盒` | 只保留「沙盒网络」一行时显示 `共 1 条`；不得显示分页控件。 |
| DEPT-T3 | `mock-admin-token`，初始路径 `/system/dept?status=disabled` | mock 过滤会保留必要祖先「沙盒网络」和命中的「运营部」，底栏显示 `共 2 条`。此用例锁定「计数含必要祖先」口径。 |
| DEPT-T4 | `mock-admin-token`，初始路径 `/system/dept?keyword=不存在` | 既有无结果空态仍出现；不显示 `共 0 条`，也不显示分页控件。 |

### 5.2 字典右侧空态按钮（`DictPage.test.tsx`）

| 用例 ID | 输入 | 必须观察到的输出 |
| --- | --- | --- |
| DICT-T1 | `mock-admin-token`，不选择任何选项组，左栏已有出厂选项组 | 右侧包含标题 `在左边选一个选项组` 的 `Empty` 内部有一个可点击按钮 `新建选项组`；点击后出现既有新建选项组弹窗输入框（占位文案 `例如：客户来源`）。不得自动发 POST，不得自动选择组。 |
| DICT-T2 | `mock-viewer-token`，不选择任何选项组 | 右侧同一空态里没有 `新建选项组` 按钮；页面其他新建入口也仍按既有权限隐藏。 |

### 5.3 系统自带选项组删除禁用原因（`DictPage.test.tsx`）

| 用例 ID | 输入 | 必须观察到的输出 |
| --- | --- | --- |
| DICT-T3 | `mock-admin-token`，选择 `用户状态`，打开详情区「更多」 | `删除选项组` 菜单项存在且禁用；悬停或聚焦该禁用项后出现 tooltip 文本 `系统自带字典正被系统功能使用，不能删除`；不出现删除确认弹窗。 |
| DICT-T4 | `mock-admin-token`，选择 `客户来源`，打开详情区「更多」 | 与 DICT-T3 相同，证明范围不限于「用户状态」。 |
| DICT-T5 | `mock-admin-token`，选择插件来源 `审批状态`，打开详情区「更多」 | 删除仍禁用；不得显示系统自带专属文案，至少显示既有通用原因 `系统或插件在用，不能删除`。 |
| DICT-T6 | `mock-admin-token`，选择自建 `请假类型`，打开详情区「更多」 | `删除选项组` 不处于禁用态；未点击确认前不得删除或改变列表。 |

### 5.4 深色冒烟口径

执行层不修改 `web/e2e/menu-smoke.spec.ts`；`GATE-02` 的既有深色冒烟必须继续通过。审校额外核对实现没有为按钮、底栏、tooltip 写死浅色颜色：按钮必须使用 Semi Button 主题机制，底栏文字必须使用 Semi/Tailwind 主题变量，空态仍走共享 `Empty`（其明暗插画逻辑不变）。

## 6. 界面对照结论（只作设计依据，不扩大范围）

- SaiAdmin/若依/GVA 的列表页通常把总数和分页控件放在表格下方形成明确收尾；若依常见口径是 `total > 0` 才显示底部总数。部门树本任务明确不做分页，因此采用「只在有结果时显示总数」的总数型底栏。
- Filament 5.x 表格空态支持 empty state actions，用动作按钮把空态变成下一步入口；本任务照此在右侧空态内部补「新建选项组」，不是把用户再引回顶部找按钮。
- 成熟后台对禁用的破坏性操作应告诉用户为什么不能点；禁用原因用 `Tooltip` 紧邻禁用项出现，不改成可点、不绕过权限或后端限制。

## 7. Semi MCP 查询记录（规划层已执行）

通过本机 `@douyinfe/semi-mcp` 的 stdio JSON-RPC 接口查询，版本均固定 `2.104.0`；结果已存到工作目录 `semi-mcp-results.json`：

| 调用 | 关键结论 |
| --- | --- |
| `get_semi_document {componentName:"Empty", version:"2.104.0"}` | `Empty` 支持 `image`、`darkModeImage`、`title`、`description`，并支持用 `children` 自定义行动内容。 |
| `get_semi_document {componentName:"Button", version:"2.104.0"}` | `type` 可为 `primary`，`theme` 可为 `solid`；按钮有 `icon`、`disabled` 等标准属性。 |
| `get_semi_document {componentName:"Tooltip", version:"2.104.0"}` | `content` 承载提示内容；默认 `trigger` 为 `hover`，children 为 disabled 时 Semi 可包一层 span。 |
| `get_semi_document {componentName:"Dropdown", version:"2.104.0"}` | `Dropdown.Item` 支持 `disabled` 与 `type="danger"`。 |
| `get_semi_document {componentName:"Table", version:"2.104.0"}` | `pagination` 可设为 `false`；`footer` 可渲染表格尾部；本任务不要求必须使用 `footer`，但总数式收尾必须贴近表格。 |
| `get_semi_document {componentName:"Pagination", version:"2.104.0"}` | `showTotal`、`showSizeChanger` 是分页能力；本任务明确不启用分页控件。 |

## 8. 设计高标准清单逐项回答（UI 单点改动适用性）

| 编号 | 回答 |
| --- | --- |
| D1 主从与读写分离 | 不涉及：不改数据库、后端读取路径或连接。 |
| D2 连接池 | 不涉及：无后端连接变化。 |
| D3 分库分区 | 不涉及：无表结构或数据分布变化。 |
| D4 全局编号 | 不涉及：不新增记录；接口 id 仍按字符串消费。 |
| D5 事务一致性 | 不涉及：不新增写流程；删除/新建提交流程沿用既有接口。 |
| D6 慢查询治理 | 不涉及：不新增查询，客户端只递归统计已加载树。 |
| H1 多实例无状态 | 不涉及：纯前端展示状态，不引入服务端状态。 |
| H2 会话共享 | 不涉及：登录和 Cookie 会话链不变。 |
| H3 故障切换 | 不涉及：无部署拓扑变化。 |
| H4 健康检查 | 不涉及：无服务健康面变化。 |
| H5 优雅停机 | 不涉及：无进程生命周期变化。 |
| A1 任务队列 | 不涉及：不新增后台任务。 |
| A2 重试 | 不涉及：查询重试沿用 React Query 既有策略，不新增写重试。 |
| A3 死信 | 不涉及：无消息队列。 |
| A4 幂等 | 相关但不变：空态按钮只开弹窗；真正新建仍走既有幂等封装。 |
| A5 分布式定时任务与锁 | 不涉及：无定时任务或锁。 |
| A6 容量目标（QPS/在线数/P99） | 不涉及后端容量；前端不新增请求，计数为 O(已加载节点数)。 |
| A7 进程或协程模型 | 不涉及：不改 Workerman/浏览器执行模型。 |
| A8 背压 | 不涉及：无流式或批量写入。 |
| C1 分级 | 不涉及：不新增缓存层；React Query 数据仍按既有 key 失效。 |
| C2 失效 | 相关但不变：新建/删除后的刷新沿用既有 invalidate 逻辑。 |
| C3 击穿与雪崩防护 | 不涉及：无缓存风险面变化。 |
| T1 限流 | 不涉及：不新增请求。 |
| T2 熔断降级 | 不涉及：无外部服务调用。 |
| T3 超时 | 不涉及：沿用统一 request 封装。 |
| S1 本机与对象存储可替换 | 不涉及：无文件存储。 |
| S2 CDN | 不涉及：无静态资源分发变化。 |
| X1 鉴权 | 相关：按钮显隐继续使用服务端下发权限码对应的 `useCan`；前端显隐不替代后端鉴权。 |
| X2 审计 | 相关但不变：本任务不新增写操作；新建/删除审计仍由既有后端流程负责。 |
| X3 密钥 | 不涉及：不接触密钥、token 或本地凭证。 |
| X4 加密 | 不涉及：无密码学或传输加密变化。 |
| X5 合规 | 不涉及：无个人信息字段新增；部门负责人等既有展示不变。 |
| O1 日志 | 不涉及：不新增前端/后端日志。 |
| O2 指标 | 不涉及：无运营指标变化。 |
| O3 链路追踪 | 不涉及：沿用 request_id 信封，不新增链路。 |
| O4 告警 | 不涉及：无告警规则。 |
| M1 备份恢复与 RPO/RTO | 不涉及：无数据迁移或备份变化。 |
| M2 容灾 | 不涉及：无部署容灾变化。 |
| M3 升级回滚 | 相关但简单：纯前端小改，回滚为回退对应前端提交/制品；无数据库回退。 |
| M4 灰度 | 不涉及：试点任务不发布、不出生产包。 |
| M5 数据迁移 | 不涉及：禁止改迁移。 |
| E1 隔离 | 不涉及：无多租户数据边界变化。 |
| E2 插件隔离 | 相关：插件来源选项组继续按 `source.kind === "plugin"` 区分，不得混入系统自带文案。 |
| E3 国际化 | 相关：新增中文文案必须放 `web/src/i18n/locales/zh-CN/dict.ts`，组件不得硬编码。 |
| Q1 压测 | 不适用性能压测：无后端热点；以既有单元测试与 Playwright 冒烟作回归门禁。 |
| Q2 混沌 | 不涉及：无基础设施故障注入需求。 |
| Q3 契约 | 相关：不改 OpenAPI；`php tests/http-error-data-test.php` 与类型检查必须过，防止信封/类型漂移。 |
| P1 单机请求吞吐 | 不涉及：无服务端吞吐变化。 |
| P2 延迟分位 | 不新增网络请求；前端计数 O(n) 且只作用于已渲染树，预期无可见延迟变化。 |
| P3 AI 流式并发路数 | 不涉及：无 AI/SSE。 |
| P4 发版不停服 | 不涉及：本任务不发布。 |
| P5 单进程崩溃自愈 | 不涉及：无服务进程改动。 |
| P6 常驻内存安全 | 不涉及后端常驻内存；前端不得引入模块级可变业务状态。 |
| G1 分环境配置、热更新与配置中心 | 不涉及：不新增环境变量或配置开关。 |
