# SandAdmin 1.x CRUD 开发 MCP 高标准设计方案（Fable 5.2 主设计）

- 模型：claude-fable-5-2-medium（单会话无子代理，硬超时 720s）
- 退出码：143 | 超时：1 | 耗时：724s | 产文字节：   51270

---

# SandAdmin 1.x「项目感知型 CRUD MCP」高标准设计方案

- 设计基线：`./repo`，分支 `release/1x-sandai-ready-1219`，提交 `a38bc50d`。
- 工作方式：全程只读实查源码；未修改 `./repo` 任何文件、未建分支、未提交、未启动子代理。
- 范围：只谈 SandAdmin 1.x 宿主（`server/` + `admin-web/`）与其插件规范；不涉及任何具体业务系统。
- 本文所有路径都是仓库里实际存在的路径；标「待施工核实」的是我没有条件在只读环境下验证的点，集中列在附录 C。

---

## 0. 先说结论

1. **做一个只在开发期存在的本地 MCP 服务 `tools/crud-mcp/`**（stdio，JSON-RPC 2.0，PHP 8.4 实现），只有 5 个工具：`inspect_project`、`plan_crud`、`apply_crud`、`verify_crud`、`rollback_crud`。
2. **人只说一句话**（例如「加一个外部 MCP 服务登记，字段有名称、地址、传输方式、状态、备注」）。AI 调用时只需要 4 个必填项：资源名、中文标题、增长类型、字段表。其余 20 多个落点（表名、迁移序号、双库 SQL、接口路径、权限码、错误码、菜单、目录、命名、前端页面位置、测试位置）全部由工具从仓库现状推出来，并逐条给出依据。
3. **工具里不放业务代码模板**。带风格的代码（控制器、服务、仓储、页面、弹窗、测试）以仓库里现成的真实 CRUD 切片为样例，由工具产出「改名草稿 + 施工简报」，AI 在草稿上按新字段改完；有机器门禁的格式（双库迁移、OpenAPI 片段、编号登记）由工具按规则精确产出。项目规矩变了，样例跟着变，工具不用改。
4. **写盘是事务**：先干跑出 diff，再原子写入，未提交前一键回滚；已有文件只做「锚点追加」，永不覆盖手写代码；`*.generated.*` 只通过现有的 `tools/contract-build` 重新生成。
5. **一期只做宿主模式**，插件模式只探测不写入。理由是仓库里目前没有一个可当样例的插件 CRUD，且插件脚手架模板与宿主门禁已经互相矛盾（见 1.3 节证据），在这块地基上生成只会重演「死模板」问题。
6. **有一处必须老板先拍板**：仓库现行规矩明文写着「不做代码生成器」，本方案是对这条基线的修订，不是绕过。见 0.2 节。

### 0.1 实查到的关键事实（设计依据）

| 事实 | 证据（仓库真实路径） | 对设计的影响 |
| --- | --- | --- |
| 路由不是手写的，全部由契约生成 | `server/plugin/sandadmin/config/route.php` 只 `require` `route.generated.php`；生成器是 `tools/contract-build` → `Sandadmin\Contract\Build\ContractBuild`；源是 `contract/openapi.yaml`（`x-handler`、`x-permission`、`x-error-codes`） | 加一个 CRUD 的后端入口 = 改 `contract/openapi.yaml` 四处 + 跑 `php tools/contract-build`。工具不碰任何生成物 |
| 权限树、侧栏菜单、错误码也在契约里 | `contract/openapi.yaml` 的 `x-permission-tree`、`x-sidebar-menus`、`x-error-catalog` 段；生成 `src/Contract/Generated/PermissionRegistry.php`、`ErrorCodeRegistry.php` | 菜单和权限不需要 SQL、不需要表单，追加契约块即可 |
| 宿主里同时存在 3 种后端 CRUD 写法 | A 聚合式：`src/Http/OrgController.php` + `src/Http/BizKernel.php` + `src/Module/Org/PostService.php`（SQL 在服务里）；B 自装配式：`src/Http/AnnouncementController.php` + `src/Module/Announcement/{AnnouncementHttp,AnnouncementRuntime,AnnouncementService,AnnouncementRepository,...}`；C 模块内控制器式：`src/Module/Ai/AiAdminController.php` + `AiProviderRepository.php`（雪花主键、`version` 乐观锁、软删） | 任何一套写死的模板至少与其中两种不符。必须按样例切片生成 |
| 规范文档里的骨架与真实代码不一致 | `.agents/skills/sandadmin1x-backend/references/backend-structure.md` 第六节示例是 `Sandadmin\Http\Controller\System\RoleController` + `#[Permission]` + `contract_response()`；实际没有 `src/Http/Controller/` 目录，真实代码用 `PermissionRegistry::POST_INDEX` 常量 + `ApiOutcome` | 探针以代码和机器门禁为准，文档只作提示；不一致处作为「漂移」报告出来 |
| 权限动作名与文档不同 | 文档举例 `system:role:read`/`save`；契约里实际是 `index/create/update/delete`（`x-permission-tree`） | 权限动作从契约里读，不写死 |
| 迁移有严格机检 | `tools/check-db-schema.php`：PG 在 `database/migrations/`、MySQL 在 `database/migrations/mysql/`，同名配对，序号连续（当前到 `0040`），文件头必须有 `迁移版本（release_version）` 与 `兼容标记`，一份文件一个结构单元，索引单独成文件，禁 `IF NOT EXISTS` | 迁移属于「规则即代码」的确定层，由工具精确产出，再交给这个门禁复核 |
| 结构摘要要连真库生成 | `server/README.md`：`schema-contract.json`（PG 与 `mysql/` 各一份）「必须由干净参考库实际升级并演练 down 后生成，CI 按 PG15/PG17/MySQL8.4 逐字节复核」 | 工具离线产不出这两份文件，必须如实标成「需库步骤」，不能假装完成 |
| 新表要登记编号策略 | `server/plugin/sandadmin/database/id-strategy.json`（每表 `physical_key`、`write_strategy`、`writers`）；`docs/legacy-id-cutover.md`：「未知 writer 无论模式都会冻结写入」 | 这是 AI 最容易漏的落点，工具负责追加 |
| 前端靠目录自动收集 | `admin-web/src/routes/index.tsx`（`import.meta.glob('./modules/*.tsx')`）、`src/i18n/i18n.ts`（`./locales/zh-CN/*.ts`）、`src/mocks/handlers/index.ts`（`./*.ts`） | 前端几乎全是新增文件，对已有文件的改动可以压到 0～1 处 |
| 前端 CRUD 也有多种写法 | `src/pages/org/posts/PostsPage.tsx`（URL 同步查询 + `Table` + `Pagination` + `Modal` 表单）、`src/pages/system/ai-providers/AiProvidersPage.tsx`（`Card`，无分页）、`src/pages/org/depts/DeptFormSheet.tsx`（侧滑表单）；公共件有 `components/ListPage.tsx`、`components/table/SaTable.tsx`、`hooks/useCrudModal.ts` | 同上，页面也按样例生成；样例可按层分别选 |
| 模块必须带两类测试目录 | `tools/check-module-tests.php`：每个 `src/Module/<名>` 必须有 `tests/Unit/Module/<名>` 和 `tests/Integration/Module/<名>` 且至少一个 `*Test.php` | 清单里必须包含测试文件，否则门禁必挂 |
| 已有运行期开发 MCP | `src/Http/McpController.php`（`POST /api/admin/mcp`，无状态 HTTP，`mcp/sdk` 0.9.0），4 个 `dev_*` 工具在 `src/Infra/Mcp/Dev/`；说明见 `server/plugin/sandadmin/docs/mcp-dev.md` | 与本工具边界必须划清，见 3.4 节 |
| 已有一个脚手架先例 | `tools/sand-plugin-init.php` + `tools/plugin-templates/`（12-19 合入） | 既是先例，也是反面教材，见 1.3 节 |

### 0.2 必须先拍板的冲突：现行规矩写着「不做代码生成器」

现行条文：

- `.agents/skills/sandadmin1x-backend/SKILL.md` 第 10 条：「不做代码生成器——网页版、命令行脚手架都不做（生成业务代码的工具才算…）【老板 2026-11-17 已定 R-2】」
- `.agents/skills/sandadmin1x-backend/references/backend-structure.md` 第二节：内核不做「代码生成器（含网页版与命令行脚手架…不留口子）」
- `.agents/skills/sandadmin1x-ai-loop/references/mcp.md`（R-6）与 `server/plugin/sandadmin/docs/mcp-dev.md`：开发期 MCP「不做代码生成」
- `.agents/skills/sandadmin1x-frontend/SKILL.md`：「禁止做代码生成器页面/接口」
- `tools/contract-设计.md`：「不生成控制器、模型、页面等业务代码」

本任务是老板 12-20 的新指令，方向与上面相反。我的处理意见：

| 项 | 建议 |
| --- | --- |
| 保持不变的部分 | 内核运行期不带任何生成能力；不做网页生成器页面和接口；运行期 `McpController` 继续不做代码生成；发布包里不出现本工具 |
| 需要修订的部分 | 把「不做命令行脚手架」改成「允许开发期、仓库本地、项目感知型的 CRUD MCP（`tools/crud-mcp/`），禁止表单式/死模板式生成器」 |
| 落地方式 | 在一期任务包开工前，先由人审合入一个只改上述 5 处文字的提交（门禁与规矩文件改动本来就要求人审）。这个提交不属于并行任务包 |
| 不拍板的后果 | 任务包做出来的东西会被 `sandadmin1x-backend` 第 10 条直接判违规，审计必然打回 |

---

## 1. 定位与核心破局点

### 1.1 一句话定位

它不是「填表出代码」的生成器，而是**让 AI 按这个仓库自己的写法加一个完整 CRUD 的施工护栏**：告诉 AI 该动哪些文件、照哪个样例写、哪些规矩不能碰；把有机器门禁的部分写准；把写盘做成可回滚的事务；最后用仓库自己的门禁验收。

### 1.2 回应死穴一：要理解和填写的表单太多

传统生成器的表单之所以多，是因为它要靠人把「项目知识」一项项填进去：表前缀、模块名、命名空间、菜单挂哪、权限前缀、每个字段的查询方式/表单控件/字典/是否列表显示。这些信息在本仓库里绝大多数**已经存在于代码和契约中**，可以直接读出来。

| 传统表单项 | 本方案怎么得到 | 人/AI 还要不要填 |
| --- | --- | --- |
| 表前缀、命名空间、目录 | 探针读 `contract/openapi.yaml` 的 `x-handler`、样例切片的文件位置 | 不填 |
| 迁移序号、版本号、文件头格式 | 读 `database/migrations/` 最新一份（当前 `0040`，头部 `迁移版本（release_version）：1.1.0；兼容标记：compatible`） | 不填 |
| 接口路径、方法名、路径参数名 | 读已有切片的规律：`/api/admin/v1/posts`、`{post_id}`、`postsIndex/postsStore/postsUpdate/postsDestroy` | 不填 |
| 权限码前缀与动作 | 读 `x-permission-tree`：`system:post` + `index/create/update/delete` | 不填 |
| 菜单位置、图标 | 读 `x-sidebar-menus`；默认与样例同组 | 不填（可选覆盖） |
| 错误码 | 按已有规律派生 `<资源>_NOT_FOUND`、`<资源>_<唯一字段>_TAKEN`，复用 `STALE_VERSION`、`IDEMPOTENCY_KEY_REUSED` | 不填 |
| 主键类型 | 由「增长类型」一项决定，规则写死在工具里（见 5.4 节） | **填 1 项**：`growth` |
| 字段的列表显示/表单控件/查询方式 | 按字段类型取默认（`status` → 状态标签 + 启停筛选；`string` 首个必填字段 → 关键词搜索；`enum` → 下拉），页面细节由 AI 在草稿上改 | 不填（字段上可选 3 个标记） |
| 字段表 | 只有这一样是项目里读不出来的 | **填**：名字、类型、中文名 |

最终必填只有 4 项：`resource`、`title`、`growth`、`fields`。其中 `growth`（可预见 / 持续增长）我特意保留为必填，因为主键编号规则是铁律，这一项选错的代价是改主键，工具不应该替人猜；AI 通常能从一句话需求里判断出来，并在计划里写明理由供人确认。

另外一条减负原则：**工具不提问，只列假设**。推不出来或把握不大的项（比如多词资源的权限码写 `system:mcp-server` 还是 `system:mcp_server`），工具取默认值照常出计划，同时放进 `assumptions` 列表并附依据。人看计划时一眼确认或改掉，不存在一问一答的多轮表单。

### 1.3 回应死穴二：死模板与项目规范不匹配，一定制就不能复用

死模板的根本问题是「模板和项目是两份东西，各自演化」。本仓库里已经有现成的证据：

| 模板里写的（`tools/plugin-templates/`） | 宿主实际规矩 | 结果 |
| --- | --- | --- |
| `database/migrations/0001_create_record.sql.tpl` 用 `CREATE TABLE IF NOT EXISTS` | `tools/check-db-schema.php` 与 `database/README.md` 明令禁止 `IF NOT EXISTS` | 模板生成的迁移过不了宿主门禁口径 |
| 迁移文件头 `-- target_version: 0.1.0` / `-- change_kind: compatible` | 宿主文件头是 `迁移版本（release_version）：x.y.z；兼容标记：…` | 两套头部格式 |
| 双库写在同一个文件里（`TIMESTAMP`） | 宿主分 PG 根目录 + `mysql/` 子目录，用 `timestamptz(0)` / `datetime(0)` | 目录与类型都不同 |
| `ExampleController.php.tpl` 手拼 JSON 信封、自己生成 `request_id` | 宿主用 `ApiOutcome` + `RequestContextStore::ensure` | 响应壳写法不同 |
| 目录是 `src/`、`database/migrations/`、`plugin-web/` | `.agents/skills/sandadmin1x-plugin/references/contract.md` 写的是 `server/`、`migrations/`、`web/` | 模板与契约文档互相矛盾 |

这份模板合入才一天就已经和项目规矩不一致。本方案从机制上消掉这个问题，靠的是三条：

1. **样例就是模板**。带风格的代码不存在工具内置版本，来源只有仓库里的真实切片。团队把 `PostService` 的写法改了，下一次生成自然跟着变。
2. **格式权威是门禁，不是工具**。确定层（迁移、契约片段）的格式从最新一份真实文件和门禁脚本里取，产出后立刻交给 `tools/check-db-schema.php`、`tools/contract-build --check` 复核。工具写错会当场暴露，而不是等到合并。
3. **定制不会失去复用**。生成后的文件就是普通源码，没有模板占位、没有「重新生成会覆盖」的区域。后续加字段走增量计划：工具只新增迁移、追加契约块，对已经被人改过的文件只给出修改指引，不重写（见 4.6 节）。

对不同团队/不同项目规则的适配，靠 4.5 节的「探测 → 规则覆盖 → 样例钉选」三级机制，不靠改工具代码。

### 1.4 人与代码分层

| 层 | 要求 | 本方案的做法 |
| --- | --- | --- |
| 面向人 | 一句话需求，一份看得懂的计划，一句话结论 | 计划输出里 `summary` 是给人看的中文短句（将新增几张表、几个接口、哪个菜单、哪些假设要确认）；不把类名、门禁编号塞给人 |
| 面向 AI | 工具少、参数少、报错能指到文件和下一步 | 5 个工具；每个错误带 `code` + `where` + `next`（下一步该调哪个工具或改哪个文件） |
| 底层实现 | 简单直接，不抽象 | 不做模板引擎、不做插件化生成器框架、不做 AST；改名靠字符串映射，追加靠文本锚点，校验靠调用仓库现成脚本。预计 PHP 源码量级在两三千行以内（待一期实测） |

---

## 2. 全量能力清单与一期减法

### 2.1 按工业级标准列全

| 编号 | 能力 | 高标准应达到的水平 |
| --- | --- | --- |
| F1 | 项目探针 | 无参数识别仓库形态、目录、契约源、迁移现状、已有 CRUD 切片、自动收集点、门禁命令；每个结论带证据路径；发现文档与代码不一致时报告漂移 |
| F2 | 规则契约 | 探测结果可被一份可选的仓库内规则文件覆盖；只写差异；每个取值可追溯来源（探测/规则/内置） |
| F3 | 样例切片选择 | 按层（迁移/后端/前端/测试）分别选最合适的样例；支持人工钉选；样例缺失时明确拒绝而不是套内置模板 |
| F4 | 计划与干跑 | 输入规格 → 完整文件清单 + 确定层 diff + 假设列表 + 硬拦截结果；不写盘 |
| F5 | 双库迁移产出 | PG 15/17 与 MySQL 8.4 成对的 up/down；一份一个结构单元；索引单独成文件；类型映射固定；序号连续 |
| F6 | 契约片段产出 | `contract/openapi.yaml` 的 paths、权限树、侧栏菜单、错误码四处锚点追加，保留原文件注释与排版 |
| F7 | 后端仿写 | 控制器、模块类、异常、审计、幂等、测试，按样例切片改名成草稿，字段相关行标出待改点 |
| F8 | 前端仿写 | API 文件、列表页、表单弹层、页面测试、i18n 词条、MSW mock、路由登记，按样例改名成草稿 |
| F9 | 安全增量 patch | 已存在资源上加字段/加动作：新增迁移、追加契约；对人改过的文件三方合并，冲突不落盘 |
| F10 | 幂等重跑 | 相同规格 + 相同仓库状态重复执行无副作用；仓库状态变了计划自动作废 |
| F11 | 原子写入与回滚 | 全部成功或全部不动；未提交前一键恢复；崩溃后自动恢复 |
| F12 | 自检验收 | 草稿是否改完、契约锚点是否齐全、只动了清单内文件；分快/全两档调用仓库门禁；失败项定位到文件和规则 |
| F13 | 硬规则拦截 | 主键编号、双库、命名、时间字段、外键同型、路径与权限码冲突在写盘前拦下 |
| F14 | 宿主/插件双模式 | 同一套工具，按目标切换命名空间、路由前缀、表前缀、权限域、迁移目录、前端目录 |
| F15 | 多风格适配 | 同仓库多种写法并存时可选；不同团队仓库不改工具即可适配 |
| F16 | 零配置接入 | 主流 AI 客户端克隆仓库后即可用；不需要令牌、数据库、网络 |
| F17 | 需库步骤编排 | 在已配置测试库的前提下跑「升级→回退→再升级」、生成两份 `schema-contract.json`；从不自己起数据库 |
| F18 | 从已有表反向生成 | 对已存在的表（如只有表没有页面的）反推规格生成接口与页面 |
| F19 | 关联与复杂形态 | 树形、主从表、多对多、导入导出、批量操作、数据范围 |
| F20 | 浏览器冒烟产出 | 为新页面生成 Playwright 冒烟用例 |
| F21 | 运行期联动 | 生成后通过运行期开发 MCP（`dev_run_phpunit`、`dev_inspect_routes`）在实例上复核 |
| F22 | 可观测 | 每次调用留本地运行记录（规格摘要、文件清单、门禁结果、耗时），可回放 |

### 2.2 一期保留项

| 编号 | 一期范围 |
| --- | --- |
| F1 | 全做（宿主形态完整探测；插件形态只识别并报告） |
| F2 | 做：可选文件 `tools/crud-mcp/project-rules.json`，只支持样例钉选、默认菜单组、默认删除方式、额外禁写路径四类覆盖 |
| F3 | 做：按层选样例 + `like` 钉选 |
| F4 | 全做 |
| F5 | 做：建表 + 单列/组合索引 + 加列（加列用于增量） |
| F6 | 全做 |
| F7、F8 | 做：改名草稿 + 待改标记 + 施工简报 |
| F9 | 做一半：确定层增量（新迁移、契约追加）全做；仿写层只出修改指引，不自动合并 |
| F10、F11、F12、F13 | 全做 |
| F16 | 做：stdio + 各客户端配置片段输出 |
| F17 | 做一半：只在 `verify_crud` 的 `full` 档、且环境变量已指向现成测试库时执行；否则如实报「未完成：需库」 |
| F22 | 做：`server/runtime/crud-mcp/` 下的运行记录（该目录已在 `server/.gitignore` 的 `/runtime` 内） |

### 2.3 一期不做 / 推迟项（减法表）

| 编号 | 减掉什么 | 理由 | 以后补的代价 |
| --- | --- | --- | --- |
| F14 | 插件模式的写入（计划与落盘） | 仓库里没有可当样例的插件 CRUD；`tools/plugin-templates/` 与宿主门禁、与 `contract.md` 三方互相矛盾（1.3 节）；`server/.gitignore` 把 `/plugin/*` 除 `sandadmin` 外全忽略，插件权威仓在仓库之外，目录约定未定稿 | 模式差异已收敛成一张「形态表」（命名空间、路由前缀、表前缀、权限域、迁移目录、前端目录），补的时候是加一个形态探测 + 一个真实插件样例，生成逻辑不动。前提是先把插件目录约定三方对齐 |
| F9 | 仿写层的三方自动合并 | 需要保存「上次生成的基线内容」才能可靠合并，会引入一份入库账本；一期先用「不重写、只给指引」保证安全 | 加一份入库账本（每文件基线哈希 + 规格快照）和 `git merge-file` 调用，约一个任务包 |
| F15 | 自动识别并评分多种风格 | 一期用「按层选样例 + 人工钉选」已能覆盖本仓库 3 种后端写法；自动评分没有真实多仓库数据支撑，容易做成玄学 | 在探针里加评分函数，不影响工具契约 |
| F18 | 从已有表反向生成 | 需要解析基线迁移 `0001_baseline_1_0_0.sql` 的任意 SQL，复杂度高；新功能场景用不到 | 独立的 SQL 读取器，约一个任务包；规格结构不变 |
| F19 | 树形、主从、多对多、导入导出、批量、数据范围 | 每一种都有专门的铁律（如导出要转后台任务、数据范围要登记受限表），混进一期会把参数表撑大，违背「零表单」 | 逐个以「动作扩展」加入，每个需要一个真实样例切片；`ref:` 外键字段一期已支持 |
| F20 | 自动产出 Playwright 用例 | `admin-web/e2e/` 现有用例很少，样例不足；一期验收用人工真浏览器走查 | 有 2 个以上页面级 e2e 样例后按 F8 同样机制加入 |
| F21 | 与运行期开发 MCP 联动 | 两者身份、传输、存在条件都不同，强行联动会模糊边界；AI 可以自己两边各调 | 不需要改工具，只需在技能文档里写调用顺序 |
| F17 | 自动准备数据库 | 铁律禁止开发时擅自起库容器 | 不补，这是边界不是欠账 |
| — | 持续增长表（雪花主键）的真浏览器验收 | 一期自举剧本选的是可预见表；雪花路径只有单测与干跑金样覆盖 | 二期选一个持续增长表的真实功能再走一遍剧本即可，不需要改代码 |
| — | 非 Semi Design 前端、非 React 页面 | 铁律规定前端只有 `admin-web/` 一套栈 | 不补 |

---

## 3. 架构与运行形态选型

### 3.1 实现语言：PHP 8.4（唯一选型）

| 判据 | PHP | Node/TS | 结论 |
| --- | --- | --- | --- |
| 仓库硬依赖 | `server/composer.json` 要求 `php >=8.4`，任何开发者必有 | Node 只在 `admin-web/` 里用，纯后端开发者未必装依赖 | PHP |
| MCP 协议库 | `mcp/sdk` 0.9.0 已在 `server/composer.json` 锁定版本，运行期 `McpController` 正在用 | 需要在 `tools/` 下新开一份 `package.json` 与锁文件 | PHP，不新增依赖树 |
| 读写契约 | `symfony/yaml` 已是依赖；`Sandadmin\Contract\Build\ContractDoc` 已能读契约、`ConflictCheck` 已能查撞名 | 要重写一遍契约读取与冲突规则，两套实现必然漂移 | PHP，直接复用 |
| 与门禁同语言 | `tools/` 下 `check-db-schema.php`、`check-route-permission.php`、`check-module-tests.php`、`contract-build`、`sand-plugin-init.php` 全是 PHP | — | PHP，可在进程内直接调用同一份逻辑 |
| 需要解析 TS/TSX 吗 | 不需要：前端靠 glob 自动收集，工具只做字符串改名和新增文件，不做语法树 | Node 唯一的优势是 TS 语法树，本方案用不上 | PHP |
| TypePHP / PHPStan 口径 | 与内核同一套写法规矩，可纳入同一条 PHPStan 检查 | 另一套 lint | PHP |

结论：**PHP 8.4，复用 `server/vendor/` 里已安装的 `mcp/sdk` 与 `symfony/yaml`，不新增任何 Composer 或 npm 依赖。** 前端相关的校验（`pnpm typecheck`、`pnpm lint`、`pnpm test`）由工具以固定参数子进程调用，不需要工具自己是 Node 程序。

传输层：优先用 `mcp/sdk` 自带的 stdio 传输；如果 0.9.0 实物里没有可用的 stdio 传输（只读环境无 `server/vendor/`，未能核实，见附录 C-1），则在 `tools/crud-mcp/src/Rpc/` 写一个按行读写 JSON-RPC 2.0 的最小回路（`initialize`、`tools/list`、`tools/call`、`ping` 四个方法），不为此升级依赖。两种情况对外行为一致。

### 3.2 目录与进程

```
tools/crud-mcp/
  server.php            入口：php tools/crud-mcp/server.php（stdio）；--print-config <客户端> 输出接入片段；--selftest 自检
  schema/               5 个工具的输入/输出 JSON Schema 与 Plan 结构（冻结契约，任务包共同依赖）
  src/Rpc/              协议壳（stdio 读写、工具登记、错误封装）
  src/Probe/            项目探针（只读）
  src/Plan/             规格归一、硬规则、清单与假设（只读）
  src/Emit/             确定层产出（迁移、契约追加、编号登记）与改名草稿
  src/Tx/               路径守卫、暂存、原子写入、运行记录、回滚
  src/Verify/           锚点检查 + 门禁子进程编排
  tests/                PHPUnit 用例与夹具（用 server/vendor/bin/phpunit 跑）
  project-rules.json    可选；不存在即纯自动探测
```

- 进程模型：客户端按需拉起一个 PHP CLI 进程，stdin/stdout 走协议，stderr 只写诊断。无常驻、无端口、无网络、不连数据库、不读 `.env`。
- 状态：工具本身无状态。每次调用都重新探测仓库（见 4.1 的耗时目标），唯一落盘的是 `server/runtime/crud-mcp/` 下的运行记录与暂存区。
- 发布剔除：在 `tools/dev-only-paths.txt` 增加一行 `rm tools/crud-mcp`，与 `tools/pre-merge.sh`、`tools/package-ops` 同等对待；`tools/check-dev-refs.php` 会保证生产代码不引用它。

### 3.3 零配置接入

接入信息只有一条命令：在仓库根目录执行 `php tools/crud-mcp/server.php`。没有令牌、没有环境变量、没有端口。

| 客户端 | 接入方式 | 说明 |
| --- | --- | --- |
| Claude Code | 仓库根 `.mcp.json`（项目级） | 克隆即用 |
| Codex | `php tools/crud-mcp/server.php --print-config codex` 输出 `[mcp_servers.sand-crud]` 片段 | 贴进 Codex 配置 |
| Devin CLI | `--print-config devin` 输出片段，按其文档放 `.devin/` 项目配置 | 同上 |
| Windsurf | `--print-config windsurf` 输出片段，放用户级 MCP 配置 | Windsurf 的 MCP 配置是用户级的，做不到仓库内自带 |

各客户端配置文件的确切位置与字段名我没有联网核实，由任务包 C 按各家当期官方文档落实（附录 C-2）。

是否把 `.mcp.json` 提交进仓库，需要拍板：仓库 `.gitignore` 里有「repo-content-hygiene」口径（内部开发过程产物不进仓库），而 `.agents/skills/` 又是入库的。我的建议是**入库一个 `.mcp.json` 并登记进 `tools/dev-only-paths.txt` 剔除**，这是唯一能做到「克隆即用」的方式；如果老板认为它属于工具配置痕迹不该入库，则退回 `--print-config`，多一步粘贴。

配套的自描述：在 `.agents/skills/sandadmin1x-ai-loop/references/` 下新增 `crud-mcp.md`（什么时候用、5 个工具的调用顺序、不能用它干什么），并在 `AGENTS.md` 的「必读 skill 路由」表加一行。AI 进仓库读到 `AGENTS.md` 就知道有这套工具。

### 3.4 与运行期 `McpController`、SandAI 的边界

| 维度 | `tools/crud-mcp/`（本方案） | 运行期开发 MCP（`src/Http/McpController.php`） | 生产 MCP（`mcp.md` U-3，未实现） | SandAI（`src/Module/Ai/`） |
| --- | --- | --- | --- | --- |
| 作用对象 | 开发者本机的**工作区文件** | 一个**正在运行的开发实例** | 生产实例的管理操作 | 后台里的 AI 对话与工具 |
| 传输 | stdio，本地子进程 | 无状态 HTTP `POST /api/admin/mcp` | 无状态 HTTP | 站内 HTTP/SSE |
| 身份 | 无（等同开发者本人在终端里操作） | `SAND_MCP_DEV_TOKEN` + 回环校验 | 机器令牌 / 内核会话 | 内核会话 |
| 能做什么 | 读仓库、出计划、写源码草稿、跑门禁 | 查路由与契约、看错误日志、跑指定测试与快速门禁 | 查询与受控写 | 对话、工具调用 |
| 明确不做 | 不连库、不调接口、不改运行实例、不进发布包 | 不写代码（R-6 原文保留） | 不写代码 | 不写代码 |
| 是否登记进 `x-mcp-tools` | **不登记**（它不是框架 MCP 的工具） | 登记，`dev_only: true` | 由 `x-mcp` 生成 | 经扩展点注册 |
| 代码位置 | `tools/`，不在内核命名空间 | 内核 `Sandadmin\` | 内核 | 内核模块 |

边界句：**crud-mcp 改的是仓库里的文件，走的是「分支 → 门禁 → 合并」这条路；运行期 MCP 操作的是实例，走的是「权限码 → 审计」这条路。两者互不调用、互不依赖。** `mcp.md` 里「MCP 执行的是运行实例上的管理操作，不是往仓库写代码」这句话对运行期 MCP 继续成立。

---

## 4. 核心 MCP Tools 契约

### 4.0 工具集与调用顺序

| 工具 | 读/写 | 一句话职责 |
| --- | --- | --- |
| `inspect_project` | 只读 | 这个仓库现在是什么样、有哪些样例、有哪些规矩 |
| `plan_crud` | 只读 | 按规格算出要动哪些文件、确定层内容是什么、有哪些假设和拦截（等同干跑 diff） |
| `apply_crud` | 写 | 把计划原子落盘：确定层成品 + 仿写层草稿 |
| `verify_crud` | 只读 + 跑子进程 | 草稿改完没有、规矩守住没有、门禁过没过 |
| `rollback_crud` | 写 | 把一次落盘恢复到之前的样子 |

正常流程：`inspect_project`（可省，`plan_crud` 内部会做）→ `plan_crud` → 人看计划确认 → `apply_crud` → AI 用自己的编辑能力把草稿改完 → `verify_crud` → 不过就改、再验 → 过了由人提交。

五个工具职责互不重叠；「增量修改」不是单独的工具，而是 `plan_crud` 发现资源已存在时自动给出的另一种计划（4.6 节）。

所有工具的返回都是同一个外壳：

```json
{
  "type": "object",
  "required": ["ok"],
  "properties": {
    "ok": {"type": "boolean"},
    "summary": {"type": "string", "description": "给人看的一两句中文结论"},
    "data": {"type": "object"},
    "error": {
      "type": "object",
      "required": ["code", "message"],
      "properties": {
        "code": {"type": "string", "description": "如 RULE_VIOLATION、PLAN_STALE、PATH_REJECTED"},
        "message": {"type": "string"},
        "where": {"type": "string", "description": "文件路径或规格字段路径"},
        "next": {"type": "string", "description": "建议的下一步：调哪个工具或改哪里"}
      }
    }
  }
}
```

### 4.1 `inspect_project`

输入（全部可选，日常调用就是空对象）：

```json
{
  "type": "object",
  "additionalProperties": false,
  "properties": {
    "detail": {
      "type": "string",
      "enum": ["brief", "full"],
      "default": "brief",
      "description": "brief 只回结论；full 附每条结论的证据路径"
    }
  }
}
```

输出 `data`（项目画像）：

```json
{
  "type": "object",
  "required": ["profile_digest", "mode", "facts", "slices", "defaults", "drift", "gates"],
  "properties": {
    "profile_digest": {"type": "string", "description": "画像内容的 sha256；计划据此判断是否过期"},
    "mode": {
      "type": "object",
      "properties": {
        "host": {"type": "boolean"},
        "plugins": {"type": "array", "items": {"type": "string"}, "description": "探测到的 server/plugin/<app>，一期只报告"}
      }
    },
    "facts": {
      "type": "object",
      "description": "机器权威事实，每项形如 {value, source, evidence}",
      "properties": {
        "contract_source": {}, "contract_builder": {},
        "migration_dirs": {}, "migration_next_seq": {}, "migration_header": {}, "release_version": {},
        "id_strategy_file": {}, "api_prefix": {},
        "permission_domains": {}, "permission_actions": {}, "sidebar_icons": {},
        "frontend_globs": {}, "module_test_dirs": {}
      }
    },
    "slices": {
      "type": "array",
      "description": "探测到的 CRUD 切片",
      "items": {
        "type": "object",
        "properties": {
          "resource": {"type": "string"},
          "operations": {"type": "array", "items": {"type": "string"}},
          "table": {"type": "string"},
          "key_kind": {"enum": ["auto_increment", "snowflake"]},
          "paging": {"enum": ["offset", "cursor", "none"]},
          "backend_style": {"enum": ["aggregate", "self_wired", "in_module"]},
          "shared_files_touched": {"type": "array", "items": {"type": "string"}, "description": "这个切片依赖的共享手写文件，如 OrgController.php、BizKernel.php"},
          "files": {"type": "object", "description": "按层列出：migration/backend/tests/frontend_api/page/i18n/mock/route"}
        }
      }
    },
    "defaults": {
      "type": "object",
      "description": "按层选出的默认样例及理由",
      "properties": {
        "exemplar": {"type": "object", "properties": {"migration": {}, "backend": {}, "frontend": {}, "tests": {}}},
        "menu_group": {}, "delete_mode": {}
      }
    },
    "drift": {
      "type": "array",
      "description": "文档/模板与代码不一致之处，仅报告",
      "items": {"type": "object", "properties": {"topic": {}, "doc_says": {}, "code_says": {}, "evidence": {}}}
    },
    "gates": {"type": "array", "items": {"type": "object", "properties": {"name": {}, "argv": {}, "level": {"enum": ["quick", "full"]}}}}
  }
}
```

探测方法全部是「读文件 + 正则 + 已有解析器」，不执行项目代码：

| 探什么 | 怎么探 |
| --- | --- |
| 是否宿主仓库 | 同时存在 `contract/openapi.yaml`、`server/plugin/sandadmin/src/`、`admin-web/package.json`、`tools/contract-build` |
| CRUD 切片 | 用 `ContractDoc` 读 `paths`；同一资源路径下同时有集合 `GET`+`POST` 和单体 `PUT`+`DELETE` 即为一个切片（当前能认出 posts、roles、users、dicts、announcements、ai/providers 等） |
| 切片的后端文件 | `x-handler` → 控制器文件 → 它 `use` 的 `Sandadmin\Module\<名>\*` → 模块目录 |
| 切片的表与主键类型 | 模块文件里的 `sand_[a-z_]+` 表名 → 迁移里的 `CREATE TABLE` → `id-strategy.json` 的 `write_strategy` |
| 后端风格 | 控制器在 `src/Http/` 且多个资源共用 → 聚合式；控制器在 `src/Http/` 且模块有 `*Runtime.php` → 自装配式；控制器在 `src/Module/<名>/` → 模块内式 |
| 切片的前端文件 | `admin-web/src/api/v1/*.ts` 里出现该资源路径字面量的文件 → 引用它的 `src/pages/**` 页面 → 页面里 `useTranslation('<ns>')` → `locales/zh-CN/<ns>.ts`；`src/mocks/handlers/` 里出现该路径的文件；`src/routes/modules/` 里引用该页面的文件 |
| 权限域与动作 | `x-permission-tree` 的 `menu_key` 与 `actions` |
| 迁移现状 | `database/migrations/*.sql` 最大序号、最新一对文件的头部注释行、`mysql/` 是否配对 |
| 门禁命令 | 解析 `tools/pre-merge.sh` 的步骤，映射成固定参数列表 |
| 漂移 | 把 `.agents/skills/` 里几条可机检的说法（控制器目录、权限动作名、主键类型）与代码对比；把 `tools/plugin-templates/` 的迁移头与宿主迁移头对比 |

默认样例的选择规则（按层独立，全部可解释）：

1. 主键类型与目标一致的优先；
2. 不依赖共享手写文件的优先（`shared_files_touched` 为空的自装配式/模块内式排在聚合式前面，因为照着它写不需要改 `OrgController.php`、`BizKernel.php` 这类公共文件）；
3. 带齐测试的优先；
4. 迁移序号最新的优先（最能代表当前写法）。

耗时目标：单次探测在开发机上 1 秒量级完成（仓库只有一份 73KB 的契约和几十个迁移文件，属于估计值，**须一期实测定基线**）。所以不做缓存，避免缓存过期带来的错判。

### 4.2 `plan_crud`

输入：

```json
{
  "type": "object",
  "additionalProperties": false,
  "required": ["resource", "title", "growth", "fields"],
  "properties": {
    "resource": {
      "type": "string",
      "pattern": "^[a-z][a-z0-9]*(_[a-z0-9]+){0,2}$",
      "description": "资源英文单数、小写下划线，最多 3 个词，如 mcp_server"
    },
    "title": {"type": "string", "minLength": 1, "maxLength": 20, "description": "中文名，如 外部 MCP 服务"},
    "growth": {
      "type": "string",
      "enum": ["bounded", "unbounded"],
      "description": "bounded=数量可预见（字典、配置、登记类），主键 int 自增；unbounded=持续增长（日志、记录、单据类），主键雪花 bigint、接口输出字符串、列表用游标分页"
    },
    "fields": {
      "type": "array",
      "minItems": 1,
      "maxItems": 40,
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["name", "type", "label"],
        "properties": {
          "name": {"type": "string", "pattern": "^[a-z][a-z0-9_]{0,29}$"},
          "type": {
            "type": "string",
            "pattern": "^(string\\([1-9][0-9]{0,3}\\)|text|int|bigint|decimal\\([0-9]{1,2},[0-9]{1,2}\\)|bool|datetime|date|json|enum|status|sort|ref:[a-z][a-z0-9_]*)$"
          },
          "label": {"type": "string", "description": "中文名，用于表头、表单标签、校验提示"},
          "required": {"type": "boolean", "default": false},
          "unique": {"type": "boolean", "default": false},
          "search": {"type": "string", "enum": ["keyword", "exact", "range"]},
          "default": {"type": ["string", "number", "boolean", "null"]},
          "values": {"type": "object", "additionalProperties": {"type": "string"}, "description": "type=enum 时必填：取值 → 中文名"}
        }
      }
    },
    "like": {"type": "string", "description": "可选：钉选样例切片的资源名，如 posts；不填用自动选择"},
    "menu": {
      "type": "object",
      "additionalProperties": false,
      "properties": {"group": {"type": "string"}, "icon": {"type": "string"}, "path": {"type": "string"}},
      "description": "可选：不填则与样例切片同组、默认图标、路径按资源名派生"
    },
    "actions": {
      "type": "array",
      "items": {"type": "string", "enum": ["index", "create", "update", "delete"]},
      "uniqueItems": true,
      "description": "可选：默认四个全要"
    }
  }
}
```

说明：

- 字段里不需要写 `id`、`create_time`、`update_time`、`delete_time`、`created_by`、`updated_by`、`version`，这些由规则自动补（是否带 `delete_time` 软删与 `version` 乐观锁，默认跟随后端样例切片，并写进假设列表）。
- `status` 与 `sort` 是两个约定类型：`status` = 仓库通行的 1 启用 / 2 停用（接口出 `enabled`/`disabled`，见 `PostService::item`）；`sort` = 整数排序值。它们让最常见的两列不用任何描述。
- `ref:<资源>` 是指向已有资源的外键，列类型自动取被指向主键的类型（外键同型是 `check-db-schema.php` 的硬规则）。

类型映射（确定层用，固定不可配；与 `database/migrations/0028_create_ai_provider.sql` 及其 `mysql/` 对应文件的现行写法一致）：

| 规格类型 | PostgreSQL | MySQL 8.4 | 接口出参 |
| --- | --- | --- | --- |
| 主键（bounded） | `int GENERATED BY DEFAULT AS IDENTITY` | `int unsigned NOT NULL AUTO_INCREMENT` | 字符串 |
| 主键（unbounded） | `bigint NOT NULL` | `bigint NOT NULL` | 字符串 |
| `string(n)` | `varchar(n)` | `varchar(n)` | 字符串 |
| `text` | `text` | `text` | 字符串 |
| `int` / `sort` | `integer` | `integer` | 数字 |
| `bigint` | `bigint` | `bigint` | 字符串 |
| `decimal(p,s)` | `numeric(p,s)` | `decimal(p,s)` | 字符串 |
| `bool` | `boolean` | `tinyint(1)` | 布尔 |
| `datetime` | `timestamptz(0)` | `datetime(0)` | ISO 字符串 |
| `date` | `date` | `date` | 字符串 |
| `json` | `jsonb` | `json` | 对象 |
| `enum` | `varchar(32)` + `CHECK (… IN (…))` | 同左 | 字符串 |
| `status` | `smallint NOT NULL DEFAULT 1` + `CHECK (… IN (1, 2))` | `tinyint NOT NULL DEFAULT 1` + 同 CHECK | `enabled`/`disabled` |

主键这一行有一处需要说明：铁律写的是可预见表用 `int` 自增，但仓库存量可预见表实际是 `bigint` 自增（`0001_baseline_1_0_0.sql` 的 `sand_system_post`，`id-strategy.json` 记作 `bigint_auto_increment`）。本方案对**新表**按铁律用 `int`，同时探针把这条差异放进 `drift`；审计列 `created_by`/`updated_by` 指向 `sand_system_user(id)`，按外键同型规则仍是 `bigint`。如果老板希望新表与存量保持 `bigint` 自增，只需改映射表这一行（附录 C-3）。

输出 `data`（计划）：

```json
{
  "type": "object",
  "required": ["plan_id", "kind", "state", "derived", "assumptions", "violations", "files", "db_steps"],
  "properties": {
    "plan_id": {"type": "string", "description": "sha256(归一化规格 + profile_digest + 工具版本)"},
    "kind": {"enum": ["create", "extend"], "description": "create=新资源；extend=资源已存在的增量计划"},
    "state": {"enum": ["ready", "blocked", "applied"], "description": "blocked=有硬拦截；applied=仓库里已是这个结果"},
    "derived": {
      "type": "object",
      "description": "推导出的全部名字，每项 {value, source: detected|rules|builtin, evidence}",
      "properties": {
        "table": {}, "module": {}, "controller": {}, "api_path": {}, "path_param": {},
        "operation_ids": {}, "permissions": {}, "error_codes": {}, "menu": {},
        "frontend_dir": {}, "i18n_namespace": {}, "query_key": {}, "exemplar": {}
      }
    },
    "assumptions": {
      "type": "array",
      "description": "把握不大的默认值，等人确认；不阻塞",
      "items": {"type": "object", "properties": {"topic": {}, "chosen": {}, "why": {}, "how_to_change": {}}}
    },
    "violations": {
      "type": "array",
      "description": "硬拦截；非空则 state=blocked",
      "items": {"type": "object", "properties": {"rule": {}, "where": {}, "message": {}, "fix": {}}}
    },
    "files": {
      "type": "array",
      "items": {
        "type": "object",
        "required": ["path", "layer", "op"],
        "properties": {
          "path": {"type": "string"},
          "layer": {"enum": ["exact", "draft", "regenerated"], "description": "exact=确定层成品；draft=仿写层草稿；regenerated=由 contract-build 重新生成"},
          "op": {"enum": ["create", "append", "regenerate"]},
          "from": {"type": "string", "description": "draft 的样例文件路径"},
          "diff": {"type": "string", "description": "exact 层给出完整内容或统一 diff"},
          "todo": {"type": "array", "items": {"type": "string"}, "description": "draft 里需要按新字段改写的点"}
        }
      }
    },
    "brief": {"type": "string", "description": "施工简报：字段表、每个草稿该怎么改、必须保留的锚点、禁止的写法"},
    "db_steps": {
      "type": "array",
      "description": "离线做不了、必须连测试库的步骤",
      "items": {"type": "object", "properties": {"what": {}, "why": {}, "argv": {}}}
    }
  }
}
```

### 4.3 `apply_crud`

```json
{
  "type": "object",
  "additionalProperties": false,
  "required": ["plan_id", "spec"],
  "properties": {
    "plan_id": {"type": "string", "pattern": "^[0-9a-f]{64}$"},
    "spec": {"type": "object", "description": "与 plan_crud 完全相同的输入；工具重算 plan_id 比对，不一致即拒绝"}
  }
}
```

为什么要重传 `spec`：工具无状态，不保存计划。重算一遍得到相同 `plan_id` 才写盘，这同时保证了三件事：写的就是人确认过的那份计划；仓库状态没变（否则 `profile_digest` 变了，返回 `PLAN_STALE`，例如别人先占了迁移序号）；重复调用是幂等的（已落盘且文件哈希一致则直接返回 `state: applied`）。

输出 `data`：`run_id`、已写文件清单（含每个文件写入后的 sha256）、`contract_build`（重新生成的结果）、`todo_count`（草稿待改标记总数）、`next`（固定为「改完草稿后调用 verify_crud」）。

落盘内容：

1. **确定层成品**：两对（或多对）迁移文件；`contract/openapi.yaml` 四处追加；`database/id-strategy.json` 追加新表条目。
2. **仿写层草稿**：样例文件经改名映射后的副本，写到目标路径；字段相关的行前插入一行 `CRUD-TODO` 注释（用该语言的行注释）。
3. **重新生成**：以固定参数执行 `php tools/contract-build`，由它更新 `route.generated.php`、`PermissionRegistry.php`、`ErrorCodeRegistry.php`、`admin-web/src/api/v1/contract.generated.ts`、`tests/Contract/Generated/`。工具自己从不写这些文件。

### 4.4 `verify_crud`

```json
{
  "type": "object",
  "additionalProperties": false,
  "properties": {
    "run_id": {"type": "string", "description": "可选；不填取最近一次落盘"},
    "level": {"type": "string", "enum": ["quick", "full"], "default": "quick"}
  }
}
```

检查分三段，前一段不过不跑后一段：

| 段 | 内容 | 依赖 |
| --- | --- | --- |
| 1 自查 | 草稿里没有残留 `CRUD-TODO`；清单外没有被本次运行改动的文件；每个草稿的契约锚点齐全（类名与 `x-handler` 一致、方法齐、权限码用到、表名一致、前端路径与契约一致、i18n 命名空间存在）；确定层文件未被改动（哈希比对） | 无 |
| 2 `quick` | `php -l`（清单内 PHP）、`php tools/contract-build --check`、`php tools/check-db-schema.php`、`php tools/check-route-permission.php`、`php tools/check-module-tests.php`、`php tools/typephp_check.php`、`python3 tools/naming_check.py`（清单内文件）、`pnpm typecheck`、`pnpm lint`、清单内的 vitest 用例 | PHP、Node；不需要库 |
| 3 `full` | `tools/pre-merge.sh --fast`；新模块的 PHPUnit 单元测试；若环境变量 `PRE_MERGE_DB*` 已指向现成测试库：对两种库各跑一次「升级 → 回退 → 再升级」并生成 `schema-contract.json`，再跑新模块的集成测试 | 可选测试库（工具从不起库） |

输出 `data`：

```json
{
  "type": "object",
  "required": ["verdict", "findings"],
  "properties": {
    "verdict": {"enum": ["passed", "failed", "incomplete"], "description": "incomplete=静态全过但需库步骤未执行，不算通过"},
    "findings": {
      "type": "array",
      "items": {
        "type": "object",
        "properties": {
          "gate": {"type": "string"}, "severity": {"enum": ["error", "warn"]},
          "file": {"type": "string"}, "line": {"type": "integer"},
          "message": {"type": "string"}, "hint": {"type": "string"}
        }
      }
    },
    "pending_db_steps": {"type": "array", "items": {"type": "string"}},
    "duration_ms": {"type": "integer"}
  }
}
```

`incomplete` 是有意设计的第三种结论：没连库就拿不到两份 `schema-contract.json`，CI 必挂，这时不允许报「通过」。

### 4.5 `rollback_crud`

```json
{
  "type": "object",
  "additionalProperties": false,
  "required": ["run_id"],
  "properties": {
    "run_id": {"type": "string"},
    "discard_edits": {"type": "boolean", "default": false, "description": "草稿已被改动时，是否连改动一起丢弃"}
  }
}
```

行为：删除本次新建的文件，把被追加过的文件恢复成落盘前的原样，再跑一次 `php tools/contract-build` 让生成物回到一致状态。草稿被人或 AI 改过而 `discard_edits` 为 false 时拒绝执行并列出被改文件，避免误删手写内容。只对未提交的运行有效；已提交的用 git 回退（迁移另见 5.3 节）。

### 4.6 自适应项目规则的工程机制（重点）

**三级来源，后者覆盖前者，每个取值都带来源标记：**

| 级 | 来源 | 例子 | 何时用 |
| --- | --- | --- | --- |
| 1 探测 | 仓库现有代码、契约、门禁 | 权限动作 `index/create/update/delete`、迁移头格式、前端目录 `src/pages/<区>/<资源复数>/` | 默认，零配置 |
| 2 规则文件 | `tools/crud-mcp/project-rules.json`（可选，入库） | 「后端一律照 announcements 写」「新菜单默认挂 system 组」「默认硬删除」 | 团队想固定某个选择时 |
| 3 单次钉选 | `plan_crud` 的 `like`、`menu` | 这一次照 posts 写 | 个别例外 |

规则文件只有四类键，全部可选，只写与探测结果不同的部分：

```json
{
  "type": "object",
  "additionalProperties": false,
  "properties": {
    "exemplar": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "migration": {"type": "string"}, "backend": {"type": "string"},
        "frontend": {"type": "string"}, "tests": {"type": "string"}
      },
      "description": "按层钉选样例切片的资源名"
    },
    "menu_group": {"type": "string"},
    "delete_mode": {"type": "string", "enum": ["soft", "hard"]},
    "deny_paths": {"type": "array", "items": {"type": "string"}, "description": "额外禁写路径，只能加严不能放宽"}
  }
}
```

规则文件不能改的东西：类型映射、主键规则、双库要求、路径白名单的上限。这些是铁律，不是风格。

**样例怎么变成新代码（改名草稿）：**

1. 从样例切片和新规格各算一张名字表，覆盖所有大小写与单复数形态：

| 形态 | 样例（posts） | 新资源（mcp_server） |
| --- | --- | --- |
| 类名前缀 | `Post` | `McpServer` |
| 小驼峰 | `post` / `posts` | `mcpServer` / `mcpServers` |
| 下划线 | `post` / `post_id` | `mcp_server` / `mcp_server_id` |
| 连字符复数（路径） | `posts` | `mcp-servers` |
| 表名 | `sand_system_post` | `sand_system_mcp_server` |
| 常量前缀 | `POST_` | `MCP_SERVER_` |
| 权限键 | `system:post` | `system:mcp-server` |
| 中文名 | `岗位` | `外部 MCP 服务` |

2. 逐文件按「长的先替换、整词匹配」做字符串替换，得到草稿。不解析语法树。
3. 用样例表的字段名（从它的建表迁移读出，去掉公共列）在草稿里找出现行，在这些行前插入 `CRUD-TODO` 注释，写明「此处是样例字段 name/remark/sort，请按新字段表改写」。
4. 样例里明显属于它自己业务的片段（如 `PostService` 里统计 `user_count` 的子查询）同样会被字段扫描标出，由 AI 删除或改写。
5. 施工简报（`brief`）给出新字段表（类型、是否必填、唯一、默认值、中文名、校验上限）和每个文件的改写要点。

为什么敢把「字段展开」交给 AI 而不是工具：这一步正是带风格、带判断的部分（校验文案怎么写、列宽多少、哪个字段可点击跳转），写死在工具里就是死模板。工具的职责是保证 AI **不会漏文件、不会写错位置、不会破坏规矩、改没改完看得出来**。

**怎么保证二次增量不被破坏：**

- 生成物就是普通源码，没有「再生成会覆盖」的保留区；`CRUD-TODO` 标记在验收前必须清零，不会留在仓库里。
- 资源已存在时 `plan_crud` 返回 `kind: extend`：对比规格与现状（现状从该表的迁移序列和契约里读），只产出**新增**内容——加列迁移、契约里新增的错误码或动作块。
- 对已有的后端/前端文件，一期一律不写，只在 `brief` 里列「需要你改的位置」：哪个文件、哪个方法、要加哪个字段。人手写过的业务逻辑一个字都不会被动。
- 已发布的迁移文件永不修改，改结构只出新迁移（与 `database.md`「已发布的迁移不改名、不改内容」一致）。

=== RUN COMPLETE ===
