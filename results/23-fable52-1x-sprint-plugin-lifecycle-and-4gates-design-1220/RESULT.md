# SandAdmin 1.x 冲刺 100% 收口高标准设计方案（Fable 5.2 主设计）

- 模型：claude-fable-5-2-medium（单会话无子代理，硬超时 720s）
- 退出码：143 | 超时：1 | 耗时：726s | 产文字节：   67179

---

# SandAdmin 1.x 冲刺 100% 收口设计：核心剥离 `sand-ai` + 插件全生命周期硬契约 + 1.0 四道关标尺

- 设计基线：`./repo`（`supdger/sandadmin` `main`，HEAD `4a74ab7`「1.x 底座 + 网页安装向导 + 全套 SandAI 总合龙 (#235)」）
- 设计性质：单会话纯只读设计稿；未改 `./repo` 任何文件，未调用子代理，未运行测试/压测。文中「现状」均来自源码阅读，「目标」均为待实现设计。
- 适用规则：仓内 `AGENTS.md`、`.agents/skills/sandadmin1x-{iron-rules,plugin,design-standard}`（含 `references/contract.md`、`packaging.md`、`sandai-extension.md`）。
- 文中标「待拍板」的条目汇总在第 12 节，共 7 项。

---

## 0. 结论先行

1. **SandAI 目前是内置在核心里的，而且是双库内置**。后端 101 个源码文件、26 份宿主迁移（PG、MySQL 各一套）、15 条宿主路由、7 个权限树节点共 16 个 `ai:*` 权限码、3 个侧栏菜单、前端 3 个页面 + A2UI 渲染器全部在核心里。今天在纯 MySQL 8.4 上从零安装，同样会建出 12 张 `sand_ai_*` 表。这与「核心绝不内置 SandAI、SandAI 仅依赖 PG」两条铁律直接冲突，必须整体搬走。
2. **剥离的真正阻塞点不是搬代码，是插件迁移执行器不存在**。`PackageArchive::inspect()` 现在对任何带 `migrations` 目录或声明的插件包一律拒装（错误码 `PLUGIN_MIGRATIONS_FORBIDDEN`），`MigrationCommand` 只加载 `['host' => $dir]` 一个命名空间。也就是说 `sand-ai` 今天即使做成独立插件也装不进去。**「插件迁移执行器 + 生命周期状态机 + 生命周期锁」是整个冲刺的关键路径**，其余工作都排在它后面或与它并行。
3. **网页端的 `PackageOps` 是演示实现，不是真安装**。它用写死的 `CATALOG`（只有一个 `flow`）、按轮询推进的假进度、写死的 `1.2.0` 目标版本，且不调用真正的执行器 `PackageExecutor`。两条通道互不相通。本设计把网页通道收敛为「只登记申请 + 展示真实执行器的进度」，执行只有 `PackageExecutor` 一个实现。
4. **数据库声明字段已定名为 `databases`，不是 `supported_databases`**。`PluginPackageManifest::parse()`、插件模板 `tools/plugin-templates/manifest.json.tpl`、`contract.md` 第 3 节用的都是 `databases`，CLI 安装闸 `PackageExecutor::gateProblems()` 也已按它拦截。本设计沿用 `databases`，不再新增同义字段；缺的是版本下限、PG 扩展声明、发现/启用阶段的拦截和前端提示。
5. **启用/停用目前不存在**。`sand_system_plugin.state` 只有 `installed`/`uninstalled` 两个值，没有启停接口；而 `contract.md` 规定生产环境对插件只有「查看、启用、停用」三个动作。状态机必须补齐。
6. **前端「装上即生效、停用即隐藏」拆成两层做**：页面代码走已有的构建期收集（`admin-web/scripts/collect-plugin-pages.mjs` → `src/plugins/<app>/`），可见性由后端运行期下发的启用清单决定。这样停用不需要重新构建就立即隐藏，安装/升级随一次构建生效。运行时远程加载插件前端包按高标准列出后放进减法表。
7. **四道关**在仓内没有找到既有定义，本稿按「安全关、稳定关、高效关、开箱即用关」四道给出标尺（依据：老板「安全、稳定、高效」原话 + 「开箱即用、最少改动和配置」铁律）。若老板的四道关另有所指，第 9 节的清单按新口径重新归组即可，条目本身不变（待拍板 1）。

### 0.1 与任务书口径不一致的三处（以源码为准）

| 任务书写法 | 仓内实际 | 本稿处理 |
| --- | --- | --- |
| `server/src/Module/Package/PackageOps.php` | `server/plugin/sandadmin/src/Module/Package/PackageOps.php`（`server/src/` 不存在；内核权威源码在 `server/plugin/sandadmin/src/`） | 全文用实际路径 |
| `supported_databases` | `databases`（已定稿、已实现解析与 CLI 拦截） | 沿用 `databases`，不引入第二个名字 |
| 「迁移器」 | `server/plugin/sandadmin/src/Infra/Migration/`（`MigrationRunner` 等 19 个文件）+ 入口 `server/plugin/sandadmin/bin/migrate.php` | 在其上扩展插件命名空间 |

---

## 1. 现状基线（实地核查）

### 1.1 插件相关现状

| 能力 | 现状 | 证据 |
| --- | --- | --- |
| 清单解析 | 只解析 `app`、`version`、`kernel_api_min/max`、`databases`、`requires` 六个字段 | `Module/Package/PluginPackageManifest.php` |
| 清单其他字段 | 模板里已有 `database_requirements`、`permissions`、`migrations`、`table_prefix`、`namespace`、`source_dir`，但没有任何代码消费 `database_requirements` | `tools/plugin-templates/manifest.json.tpl` |
| 菜单/语言包 | 运行期读 `<plugin_dir>/<code>/manifest.json` 的 `menus`、`locales`；菜单 `path` 强制以 `/plugin/<code>` 开头 | `Application/Plugin/PluginManifestLoader.php` |
| CLI 安装/升级/卸载 | 真实执行器：编译闸 → 隔离复制 → Ed25519 验签 → 检查 zip → 安装闸 → 文件 journal → 解包 → 落位 → 记账 → 契约收集；失败按 journal 回滚 | `Module/Package/PackageExecutor.php`、`tools/package-ops` |
| 安装闸 | `kernel_api` 区间、`databases` 与目标库匹配、`requires` 依赖区间 | `PackageExecutor::gateProblems()` |
| 插件迁移 | **拒绝**：zip 含 `migrations` 目录段或清单声明 `migrations` 即拒 | `PackageArchive::inspect()` |
| 迁移执行器 | 支持命名空间记账（账本有 `namespace` 列、`UNIQUE(namespace, version)`），但入口只加载 `host` | `Infra/Migration/MigrationCommand.php` 第 97 行附近、`MigrationLedger.php` |
| 迁移锁 | PG 会话级 advisory lock；MySQL 按库名派生命名锁 | `Infra/Migration/MigrationLock.php` |
| 网页通道 | 演示实现：写死目录、假进度、不调执行器；并发保护是「先查后插」，两次请求可同时通过 | `Module/Package/PackageOps.php`（`CATALOG`、`nextStep()`、`guard()`） |
| 账本 | `sand_system_plugin`：`state IN ('installed','uninstalled')`；`sand_system_lifecycle_request` 记申请 | `database/migrations/0001_baseline_1_0_0.sql` |
| 启用/停用 | 无接口、无状态 | `contract/openapi.yaml` 的 `/api/admin/v1/plugins/*` 共 9 条，无 enable/disable |
| 卸载删数据 | 网页通道 `purge_data=true` 只删 `sand_system_plugin` 行（级联删扩展位覆盖），不动业务表；CLI 的 `--data` 只影响报告文字 | `PackageOps::apply()`、`PackageExecutor::uninstall()` |
| 契约聚合 | 扫 `server/plugin/*` 目录（不看账本状态），收集各插件 `contract/openapi.yaml`，生成路由清单、权限/错误码/MCP 三张注册表、前端类型 | `Contract/Build/ContractBuild.php` |
| 前端聚合 | 构建期把 `server/plugin/<app>/plugin-web/<app>/` 复制到 `admin-web/src/plugins/<app>/`（只增不删），`registry.ts` 用 `import.meta.glob` 收集；统一挂载点 `/plugin/:pluginCode/*` | `admin-web/scripts/collect-plugin-pages.mjs`、`src/plugins/registry.ts`、`src/pages/plugin/PluginHostPage.tsx` |
| 构建形态闸 | 编译制品一律拒绝安装/升级/卸载；网页通道另需 `SAND_PACKAGE_OPS=1` | `Module/Package/PackageGate.php`、`server/build-manifest.json` |

### 1.2 SandAI 在核心里的全部落点

| 层 | 位置 | 规模 |
| --- | --- | --- |
| 领域契约 | `server/plugin/sandadmin/src/Domain/Ai/` | 63 个文件 / 3,342 行（含 `AiExtension`、`AiToolRegistry`、`AiAgentRegistry`、`AiKnowledge*` 等对业务插件的四个契约） |
| 模块实现 | `server/plugin/sandadmin/src/Module/Ai/`（含 `Tool/` 5 个内置工具） | 28 个文件 / 4,920 行 |
| 基础设施 | `server/plugin/sandadmin/src/Infra/Ai/` | 10 个文件 / 1,232 行 |
| 路由 | `server/plugin/sandadmin/config/route.generated.php` 第 39–53 行，`/api/admin/v1/ai/*` 共 15 条，全部指向 `AiAdminController` | 由 `contract/openapi.yaml` 第 303–440 行生成 |
| 契约 | `contract/openapi.yaml` 与其副本 `server/plugin/sandadmin/contract/openapi.yaml`（两份内容相同）：`x-permission-tree` 的 `group_key: ai` 7 个节点、`x-sidebar-menus` 3 条 | 权限注册表 `src/Contract/Generated/PermissionRegistry.php` 含 31 处 `ai:` |
| 迁移 | `database/migrations/0015`–`0040`（26 份，各带 `.down.sql`）与 `database/migrations/mysql/` 同号 26 份；两套 `schema-contract.json` 各含 `sand_ai_` 条目 | 12 张表：`sand_ai_usage`、`_tool_audit`、`_confirmation`、`_org_config`、`_quota`、`_quota_lease`、`_provider`、`_conversation`、`_message`、`_knowledge_collection`、`_knowledge_document`、`_knowledge_chunk` |
| 菜单装配 | `Module/Menu/MenuService.php` 第 85–107、360–373 行，硬编码把 `ai:*` 归成「SandAI」目录 | — |
| 配置与容器 | `server/plugin/sandadmin/config/ai.php`；`server/config/container.php` 第 58 行登记 `AiExtensionCatalog` | — |
| 文案 | `resource/translations/zh_CN/error_detail.php` 73 条 `ai_*` | — |
| 文档 | `server/plugin/sandadmin/docs/ai-core-runtime.md`、`docs/security/threat-models/mcp-ai-tools.md` | — |
| 后端测试 | `tests/Unit/Module/Ai/`(12)、`tests/Unit/Domain/Ai/`、`tests/Unit/Infra/Ai/`、`tests/Integration/Module/Ai/`(3)、`tests/Integration/Infra/Ai/`(3)、`tests/Support/Ai/`(19)、`tests/Integration/Support/AiTestSchema.php`、`tests/Contract/Generated/AiContractTest.php` | — |
| 前端页面 | `admin-web/src/pages/ai/workbench/`、`pages/ai/knowledge/`、`pages/system/ai-providers/` | 与下面三行合计约 4,330 行 |
| 前端组件 | `admin-web/src/components/a2ui/`（渲染器、校验、类型），仅被 AI 工作台引用 | — |
| 前端接口 | `admin-web/src/api/v1/ai.ts`、`aiProviders.ts`、`knowledge.ts` | — |
| 前端路由与菜单 | `src/routes/modules/ai.tsx`、`routes/modules/system.tsx`（供应商页）、`routes/paths.ts` 3 个常量、`layouts/menuTree.tsx` 第 86–88 行硬编码权限映射 | — |
| 前端其他 | `src/i18n/locales/zh-CN/ai.ts`、`aiProviders.ts`；`src/mocks/handlers/aiProviders.ts`、`adminKnowledge.ts`、`_v1data.ts`/`adminMe.ts`/`personal.ts` 中的 AI 数据；`e2e/sandai-*.ts`、`run-sandai-playwright.mjs` | — |
| 脚手架 | `tools/plugin-templates/src/AiExtension.php.tpl`、`tools/sand-plugin-init.php --with-ai` | 保留（这是业务插件接 SandAI 的模板，不是内置 SandAI） |

**SandAI 用到的内核类**（剥离后必须成为公开的内核 API 面，按引用次数）：`Application\Error\ErrorText`、`Task\Clock`/`SystemClock`、`Infra\Db\SqlDialect`、`Infra\Http\{OutboundAddressGate,SseUpstreamConnection,CurlOutboundClient}`、`Domain\Http\Outbound*`、`Domain\Stream\*`、`Application\Stream\{StreamSession,StreamRuntime}`、`Infra\Stream\{WorkermanTicker,SseStreamWriter}`、`Domain\Crypto\KeyProviderInterface`、`Infra\Crypto\EnvKeyProvider`、`Domain\Idempotency\*`、`Infra\Idempotency\ConnectionIdempotencyStore`、`Infra\Id\SnowflakeRuntime`、`Domain\Tenancy\SingleOrgContext`、`Http\{BizKernel,ApiOutcome,PrincipalProvider,SessionPrincipalProvider,RequestContextStore}`、`Contract\Generated\ErrorCodeRegistry`、`Module\Org\OrgException`。

好消息：`Http/BizKernel.php` 里没有任何 AI 引用，AI 是通过 `AiModuleFactory` 自装配的，核心对 AI 没有反向依赖，搬走不需要改内核主链路。

---

# 模块一：核心剥离 `sand-ai` 与插件全生命周期硬契约

## 2. `sand-ai` 从主仓核心彻底剥离

### 2.1 剥离后的边界

| 归属 | 内容 |
| --- | --- |
| **核心保留** | 流式基础层（`Domain/Stream`、`Application/Stream`、`Infra/Stream`）、统一出网（`Domain/Http`、`Infra/Http`）、密钥接口、幂等、发号、MCP 双向能力（`Infra/Mcp`，不依赖 SandAI）、插件扩展点体系、迁移执行器、生命周期。这些都是通用能力，业务插件也要用 |
| **搬进 `sand-ai`** | 第 1.2 节表中除「脚手架」外的全部内容 |
| **核心新增** | 一份公开内核 API 面清单（见 2.6），把 SandAI 现在直接 `use` 的内核类登记为稳定接口 |

A2UI 的归属：`components/a2ui/` 目前只有 AI 工作台在用，后端校验器 `A2UiValidator` 也在 `Module/Ai`，协议本身是「智能体输出 → 界面卡片」。归 `sand-ai`。其他插件要往 AI 对话里放自己的卡片，走第 5.4 节的界面扩展位登记，不直接依赖 A2UI 源码。

### 2.2 独立插件目录布局

独立仓库 `supdger/sand-ai`（仓库根即发行包根）。布局与 `tools/plugin-templates/` 现有骨架对齐，不另造结构：

```text
sand-ai/
├── manifest.json                 # 见 2.3
├── README.md
├── LICENSE
├── composer.lock                 # 无第三方 PHP 依赖时为空锁，仍入库
├── sbom.cdx.json                 # CycloneDX 1.5+
├── config/
│   ├── app.php                   # ['enable' => true]（Webman 应用插件标准件）
│   ├── autoload.php              # 加载 src/autoload.php
│   ├── route.php                 # 薄壳，require route.generated.php
│   └── route.generated.php       # 由宿主 contract-build 生成
├── contract/
│   └── openapi.yaml              # 插件契约片段：路由、x-permissions、x-permission-tree、x-error-catalog、x-mcp
├── database/
│   └── migrations/               # 仅 PostgreSQL；0001 起连续，每份带 .down.sql
├── src/                          # 命名空间 SandAi\
│   ├── autoload.php
│   ├── Contract/                 # 对业务插件公开：AiExtension、AiToolRegistry、AiAgentRegistry、AiKnowledgeService 及其值对象
│   ├── Domain/                   # 原 Domain/Ai 其余部分
│   ├── Module/                   # 原 Module/Ai
│   ├── Infra/                    # 原 Infra/Ai
│   └── Controller/AiAdminController.php
├── resource/translations/zh_CN/  # 原 error_detail.php 中 73 条 ai_* 文案
├── plugin-web/sand-ai/           # 前端源，collect-plugin-pages.mjs 收集的固定位置
│   ├── index.tsx                 # 默认导出 PluginModule
│   ├── pages/{workbench,knowledge,providers}/
│   ├── components/a2ui/
│   ├── api/
│   └── locales/zh-CN.ts
├── docs/                         # 原 ai-core-runtime.md、mcp-ai-tools.md
└── tests/                        # 原 tests/**/Ai/**
```

目录名说明：`contract.md` 第 2 节写的是 `server/` + `web/`，而仓内模板和收集脚本实际用的是 `src/` + `plugin-web/<app>/`。本稿以**已实现的模板和脚本为准**，并建议把 `contract.md`、`packaging.md` 同步改过来（待拍板 2）。两份文档互相矛盾会让第一个真实插件就踩坑。

安装后落位 `server/plugin/sand-ai/`，该目录是安装产物，不进主仓（`server/plugin/README.md` 已有此规定）。

### 2.3 `manifest.json`

```json
{
  "app": "sand-ai",
  "name": "SandAI 智能助手",
  "version": "1.0.0",
  "license": "MIT",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.9.9",
  "databases": ["pgsql"],
  "database_requirements": {
    "pgsql": {
      "min_version": "15",
      "extensions": {
        "required": [],
        "optional": [
          { "name": "vector", "min_version": "0.7.0", "enables": "knowledge.vector_search" }
        ]
      }
    }
  },
  "requires": {},
  "optional_requires": {},
  "namespace": "SandAi\\",
  "source_dir": "src",
  "table_prefix": "sand_ai_",
  "migrations": {
    "namespace": "sand-ai",
    "directories": { "pgsql": "database/migrations" }
  },
  "permissions_domain": "sand_ai",
  "menus": [
    { "key": "workbench", "path": "/plugin/sand-ai/workbench", "title": "AI 对话工作台", "icon": "mail", "permission": "sand_ai:conversation:index", "sort": 10 },
    { "key": "knowledge", "path": "/plugin/sand-ai/knowledge", "title": "知识库管理", "icon": "book", "permission": "sand_ai:knowledge:index", "sort": 20 },
    { "key": "providers", "path": "/plugin/sand-ai/providers", "title": "模型供应商", "icon": "setting", "permission": "sand_ai:provider:index", "sort": 30 }
  ],
  "locales": { "backend": "resource/translations", "frontend": "plugin-web/sand-ai/locales" },
  "frontend": {
    "entry": "plugin-web/sand-ai/index.tsx",
    "route_prefix": "/plugin/sand-ai",
    "slots": ["ai.card"]
  },
  "process": [
    { "name": "stream", "profile": "stream", "reloadable": false }
  ],
  "uninstall": {
    "data_tables": "prefix",
    "export_supported": false
  }
}
```

字段说明（只列相对现状的增量）：

| 字段 | 状态 | 说明 |
| --- | --- | --- |
| `databases` | 已有 | `sand-ai` 写 `["pgsql"]` |
| `database_requirements` | 模板已有、无人消费 | 现模板写法是 `{"pgsql": ">=15"}` 字符串。本稿扩成对象以容纳扩展声明；**解析器同时接受字符串简写**（`">=15"` 等价于 `{"min_version":"15"}`），模板不用改 |
| `database_requirements.*.extensions.required` | 新增 | 缺了就不能装。检查方式只读 `pg_extension`，不替用户执行 `CREATE EXTENSION` |
| `…extensions.optional[].enables` | 新增 | 缺了能装，对应功能开关置灰并说明原因 |
| `optional_requires` | 新增 | 「装了就对接、没装也能跑」的软依赖，如 `sand-workflow` 可选对接 `sand-ai`。只参与版本区间检查，不阻止安装 |
| `permissions_domain` | 新增（可由 `ContractBuild::pluginStem()` 推出，显式写出便于审查） | 权限码域段 |
| `frontend` | `contract.md` 已列、未实现解析 | 见第 5 节 |
| `process` | 新增 | 插件要独立进程组时声明，由宿主按 `ProcessProfileInterface` 装配；1.0 `sand-ai` 可先复用宿主流式进程，不声明 |
| `uninstall` | 新增 | 见 4.6 |

**pgvector 的必需/可选边界**：现状知识库检索是 `sand_ai_knowledge_chunk.search_text` 上的 `LIKE`（`Infra/Ai/DatabaseKnowledgeProvider.php`），没有用到任何向量类型。所以 `sand-ai` 1.0 把 `vector` 列为**可选**：没装 pgvector 时照常安装，知识库用文本检索；装了才允许在后台打开「向量检索」。等向量检索成为默认引擎的那个版本，再把它移到 `required` 并升主版本。PG 版本下限 15，与宿主安装向导 `SetupService::assertSupportedVersion()` 的下限一致。

为什么 `CREATE EXTENSION` 不能放进插件迁移：`contract.md` 第 8.1 节禁止插件迁移出现 `GRANT`、`CREATE FUNCTION` 等越权语句，建扩展通常要库超级权限，而插件库账号按前缀授权。所以只做检查和提示，提示里给出 DBA 要执行的那一句。

### 2.4 路由、权限码、菜单的改名对照

| 项 | 现状（核心内） | 剥离后（插件内） | 依据 |
| --- | --- | --- | --- |
| 接口前缀 | `/api/admin/v1/ai/...` | `/api/admin/v1/plugin/sand-ai/...` | `contract.md` 第 5 节 |
| 权限码 | `ai:provider:index` 等 16 个 | `sand_ai:provider:index` 等 | 同上，域段 = `sand_` + 词干 |
| 前端路径 | `/ai/workbench`、`/ai/knowledge`、`/system/ai/providers` | `/plugin/sand-ai/{workbench,knowledge,providers}` | `PluginManifestLoader::menuEntry()` 强制前缀 |
| 侧栏目录 | `MenuService` 硬编码「SandAI」组 | 由 `manifest.menus` 生成 `plugin:sand-ai` 组（`MenuService::pluginItems()` 已支持） | — |
| 错误明细文案 | 宿主 `error_detail.php` 的 `ai_*` | 插件 `resource/translations/zh_CN/` | `manifest.locales.backend` |
| 内置工具权限 | `ai:health`、`ai:audit`、`ai:task`、`ai:org` | `sand_ai:tool_health:index` 等 | 同权限码规则 |

### 2.5 零残留剥离路径

按合并顺序分 6 步，每步独立可回退、每步合并后 `main` 都能在两种库上跑通：

| 步 | 内容 | 涉及文件 | 完成判据 |
| --- | --- | --- | --- |
| S1 | 登记公开内核 API 面；补 `sand-plugin-check.php` 对「插件只引用清单内的内核类」的检查 | 新增 `server/plugin/sandadmin/contract/kernel-api-surface.json`；改 `tools/sand-plugin-check.php` | 用现有 `Module/Ai` 源码跑检查，清单外引用为 0 |
| S2 | 插件迁移执行器 + 生命周期状态机 + 锁（第 3、4 节） | `Infra/Migration/*`、`Module/Package/*`、新宿主迁移 | 第 4.9 节验收用例全过 |
| S3 | 新建 `supdger/sand-ai` 仓，按 2.2 搬入代码并改命名空间、路由前缀、权限码；迁移原样改号为插件 `0001`–`0026`，只保留 PostgreSQL 一套 | 新仓 | 插件仓自身测试全过；`tools/sand-plugin-check.php` 通过 |
| S4 | 主仓删除 SandAI：第 1.2 节表中全部条目；`contract/openapi.yaml` 去掉 `/api/admin/v1/ai/*`、`group_key: ai`、3 条 AI 侧栏；`MenuService` 删 AI 分组硬编码；`container.php` 删 `AiExtensionCatalog`；`menuTree.tsx` 删 3 行映射；重跑 `tools/contract-build` 重新生成全部产物 | 主仓 | 2.7 节零残留门禁全过 |
| S5 | 宿主迁移序列收口（见下方「迁移历史处理」） | `database/migrations/` 两套 | 两种库全新安装后 `sand_ai_*` 表数 = 0 |
| S6 | `catalog.json` 增加 `sand-ai` 1.0.0 条目；`RELEASE-CHECKLIST.md` 的「新用户验收关卡」改写（现在还写着 0.x 的 `/core/install` 和「市场对 SandAI 点一次直接安装自动带入 SandIAM」，与 1.x 契约不符） | 主仓 | 按新清单走通一遍 |

S1 可立即开工；S3 与 S2 并行；S4、S5 必须等 S2、S3 都通过后同一个 PR 合并（否则 `main` 会出现「AI 没了、插件又装不上」的窗口）。

**迁移历史处理（本节最需要拍板的一点，待拍板 3）**

问题：`0015`–`0040` 已经在 `host` 命名空间里，`MigrationCatalog::assertVersionRules()` 要求版本从 `0001` 连续。只要这 26 份还在宿主序列里，MySQL 全新安装就一定会建 AI 表。

- **方案 A（推荐）**：趁 1.0 尚未正式发布，直接从宿主序列删除 `0015`–`0040`（两套目录各 52 个文件），宿主序列止于 `0014`；同步更新两份 `schema-contract.json`。后续宿主新迁移从 `0015` 重新编号。
  - 前提：没有任何需要保留数据的实例已经跑过宿主 `0015+`。请老板确认。
  - 对已经跑过的开发/联调库：提供一次性命令 `php plugin/sandadmin/bin/migrate.php rehome --from=host --range=0015..0040 --to=sand-ai`（仅未编译构建可用），把账本里这 26 行改挂到 `sand-ai` 命名空间并按新文件校验和对齐，**不动任何表和数据**。PG 库改挂后 `sand-ai` 可直接按「已装到 0026」接管；MySQL 库改挂到 `sand-ai` 后，因 `sand-ai` 不支持 MySQL，这些表成为「遗留表」，`sand:doctor` 如实列出，不自动删除。
  - 同时把现有角色权限里的 `ai:*` 绑定按 2.4 对照表改写为 `sand_ai:*`（同一条命令内完成，写审计）。
- **方案 B（不推荐）**：保留 `0015`–`0040`，另加宿主迁移把表「移交」给插件。否决理由：MySQL 全新安装仍会先建后弃 AI 表，核心发行包里永远带着 AI 表结构，做不到零残留。

### 2.6 公开内核 API 面

剥离后 `sand-ai` 是第一个大量使用内核类的外部插件。现在这些类散在 `Infra`、`Http`、`Application` 各层，没有哪些算公开的说法，内核一重构插件就断。

做法（不加包装层）：新增 `server/plugin/sandadmin/contract/kernel-api-surface.json`，逐条列出对插件公开的类/接口全名和起始 `kernel_api` 版本；公开类的破坏性变更必须升 `KernelApiVersion::CURRENT` 主版本，先标 deprecated 再删。首批清单 = 第 1.2 节末尾列出的类。`tools/sand-plugin-check.php` 扫插件源码的 `use Sandadmin\...`，清单外的直接判失败。现有 `deptrac.yaml` 加一层规则防止内核自己把公开类挪走。

需要单独验证的一点：AI 流式对话接口 `conversationsStream` 现在是宿主直挂路由。改成插件后要经 `Http/PluginHttpEntry::callback()` → `BizKernel::dispatchPluginHttp()` 分发。**我没有核实这条插件分发链是否支持 SSE 长连接响应**，S3 开工第一件事就是用 `sand-ai` 的流式接口打通它；不通则在 `dispatchPluginHttp` 补流式返回，这属于内核改动，归 S2 的包。

### 2.7 零残留门禁（新增机器检查，进 `tools/pre-merge.sh`）

新增 `tools/check-core-purity.php`，主仓出现以下任一即失败：

1. `server/plugin/sandadmin/` 下（不含 `tests/Support` 里明确标注的插件契约假件）出现 `sand_ai_`、`Sandadmin\\(Domain|Module|Infra)\\Ai\\`、`'ai:` 权限码；
2. `contract/openapi.yaml` 出现 `/api/admin/v1/ai/` 或 `group_key: ai`；
3. `admin-web/src/` 除 `src/plugins/` 外出现 `pages/ai`、`components/a2ui`、`api/v1/ai`；
4. 两套 `database/migrations/` 与 `schema-contract.json` 出现 `sand_ai_`；
5. 核心仓出现任何具名业务插件的运行时引用（`sand-ai`、`sand-workflow`、`sand-spatial`、`sand-oa`、`sand-iam`），白名单仅 `catalog.json`、文档、脚手架模板。

再加两条端到端判据（进 CI 双库矩阵）：

- 纯 MySQL 8.4 与纯 PG 15、PG 17 各自全新安装 → 表清单与 `schema-contract.json` 完全一致，`sand_ai_*` 为 0；登录、组织、角色、菜单、选项、公告、文件、任务、插件管理、系统更新页面的冒烟全过。
- 零插件宿主的 `/api/admin/v1/me/menus` 不含任何 AI 节点；权限树不含 `ai` 组。

### 2.8 独立仓库边界

| 项 | `supdger/sandadmin`（核心） | `supdger/sand-ai`（插件） |
| --- | --- | --- |
| 代码 | 不含任何 SandAI 代码 | 全部 SandAI 代码、迁移、前端、测试、文档 |
| 版本 | 宿主版本 + `KernelApiVersion::CURRENT` | 自己的语义化版本；用 `kernel_api_min/max` 声明兼容区间 |
| CI | 双库矩阵（PG 15、PG 17、MySQL 8.4） | 仅 PG 15、PG 17；拉取核心某个固定 tag 作测试宿主 |
| 发行 | 宿主发行包 | tag 触发构建 zip + Ed25519 分离签名 + SBOM，登记进核心的 `catalog.json` |
| 对其他插件的契约 | 扩展点、内核 API 面 | `SandAi\Contract\*` 四个契约；业务插件用 `requires` 或 `optional_requires` 声明对 `sand-ai` 的版本区间 |
| 谁依赖谁 | 不依赖任何插件 | 依赖核心；不依赖其他业务插件 |

---

## 3. 数据库引擎声明与优雅拦截契约

### 3.1 一个判定函数，四个调用点

新增 `Sandadmin\Module\Package\PluginCompatibility`（纯函数，无 IO），输入「清单 + 宿主事实」，输出结构化结论。所有阶段调用同一个函数，避免四处各写一套判断：

```php
// 宿主事实：启动后探测一次并缓存在进程内（不可变），库版本变化必然伴随重启
final readonly class HostDatabaseFacts {
    public string $driver;          // 'pgsql' | 'mysql'
    public string $serverVersion;   // '17.2' | '8.4.3'
    /** @var array<string,string> 已安装扩展 => 版本，仅 pgsql 有值 */
    public array $extensions;
}

final readonly class CompatibilityVerdict {
    public bool $installable;             // false = 拦截
    /** @var list<CompatibilityIssue> */  // code + 中文文案 + 修复建议
    public array $blockers;
    /** @var list<CompatibilityIssue> */  // 可装但功能受限
    public array $limitations;
}
```

拦截原因码（进 `contract/openapi.yaml` 的 `x-error-catalog`）：

| 错误码 | HTTP | 触发 | 给人看的文案（定稿口径） |
| --- | --- | --- | --- |
| `PLUGIN_DATABASE_UNSUPPORTED` | 409 | 宿主驱动不在 `databases` 里 | 「{插件名}」只能装在 PostgreSQL 数据库上，当前系统用的是 MySQL，所以装不了。系统其他功能不受影响。 |
| `PLUGIN_DATABASE_VERSION_LOW` | 409 | 版本低于 `min_version` | 「{插件名}」需要 PostgreSQL 15 或更高版本，当前是 {版本}。请联系负责数据库的人升级后再装。 |
| `PLUGIN_DATABASE_EXTENSION_MISSING` | 409 | 缺 `required` 扩展 | 「{插件名}」需要数据库先开启 {扩展名} 功能。请把下面这句交给负责数据库的人执行，完成后再点安装：`CREATE EXTENSION IF NOT EXISTS {扩展名};` |
| `PLUGIN_KERNEL_INCOMPATIBLE` | 409 | `kernel_api` 区间不含当前宿主（现有 `PLUGIN_VERSION_INCOMPATIBLE` 继续用于插件自身版本关系） | 「{插件名}」这个版本和当前系统版本不匹配，请换一个匹配的版本。 |
| `PLUGIN_DEPENDENCY_UNMET` | 409 | `requires` 未满足 | 要先安装「{依赖插件名}」（{版本区间}），才能装「{插件名}」。 |

文案遵守 `iron-rules`「说人话」：不出现类名、表名、驱动常量。详细技术原因（驱动名、声明值、探测值）放在响应 `data.details` 里，只在「复制问题信息」里出现。

### 3.2 四个阶段的行为

| 阶段 | 调用点 | 不兼容时的行为 | 是否落库 |
| --- | --- | --- | --- |
| **发现**（市场/详情） | `PackageOps::marketItems()`、`showPlugin()` | 条目照常展示，附 `compatibility: {installable:false, blockers:[…]}`；不隐藏（隐藏会让人以为没这个插件） | 不落库 |
| **申请安装/升级**（网页） | `PackageOps::install()`、`upgrade()`、`upload()` 进入 `enqueue()` 之前 | 直接返回 409 + 上表错误码；**不写 `sand_system_lifecycle_request`** | 不落库 |
| **执行安装/升级**（CLI/执行器） | `PackageExecutor::gateProblems()`（现已检查驱动，补版本与扩展） | `stage=gate` 失败返回；此时还没开 journal、没解包、没建表 | 不落库、不落盘 |
| **启用** | 新增的 `enable` 动作 | 拒绝启用，插件留在 `disabled`；用于「装好之后数据库被换了/降级了/扩展被删了」 | 只写审计 |
| **启动自检** | `Bootstrap/ExecutionAssemblyGuard.php` 扩展 | 不兼容的已启用插件在本进程内视为「受阻」：不挂路由、不出菜单，宿主照常启动；写一条结构化告警 | 不改状态（见下） |

启动自检不自动把状态改成 `disabled`，理由：多实例下某一台连错库不应改全局账本。受阻是进程内派生结论，后台插件页显示「已启用，但当前环境不满足运行条件」并给出原因。

「不崩、不半残落库」靠三条保证：
1. 兼容性判定排在所有副作用之前（验签之后、journal 之前），这个顺序 `PackageExecutor::applyIsolated()` 已经是对的，只需把新判定并进 `gateProblems()`；
2. 网页通道在入队前就拒绝，不产生「排队中然后失败」的申请记录；
3. 迁移执行器在执行插件迁移前再做一次断言（防御性重复检查），不匹配抛 `MigrationException`，一句 SQL 都不执行。

### 3.3 前端插件管理页

改 `admin-web/src/api/v1/plugins.ts` 与 `src/pages/system/plugins/PluginsPage.tsx`：

```ts
export interface PluginCompatibilityIssue {
  code: string;         // 上表错误码
  message: string;      // 中文一句话
  hint: string | null;  // 修复建议，可含一条可复制的命令
}
export interface PluginCompatibility {
  installable: boolean;
  blockers: PluginCompatibilityIssue[];
  limitations: PluginCompatibilityIssue[];
  databases: Array<'pgsql' | 'mysql'>;
}
// Plugin 接口新增：compatibility: PluginCompatibility
```

交互：
- 卡片上加数据库标签：「支持 PostgreSQL」「支持 PostgreSQL 和 MySQL」。
- 不可安装时，「安装」按钮置灰，按钮下方直接显示第一条 `message`（不用悬停才看到）；点「为什么装不了」展开全部原因和修复建议，命令行可一键复制。
- 有 `limitations` 时可以装，安装确认框里列出「装上后以下功能暂时用不了」。
- 即使前端判断失误直接发了请求，后端仍返回 409 和同样文案，页面用错误提示条展示，不出现白屏或原始英文报错。

验收用例（MySQL 8.4 宿主）：市场里能看到 `sand-ai` → 按钮置灰并显示「只能装在 PostgreSQL 数据库上」→ 用 curl 直接调安装接口返回 409 `PLUGIN_DATABASE_UNSUPPORTED` → `sand_system_lifecycle_request`、`sand_system_plugin`、`server/plugin/` 均无新增 → CLI `php tools/package-ops install sand-ai-1.0.0.zip` 同样拒绝且 `runtime` 工作目录无残留。

---

## 4. 插件全生命周期状态机

### 4.1 状态定义

`sand_system_plugin.state` 从两值扩为七值。稳定态四个、过渡态三个：

| 状态 | 类型 | 含义 | 路由/菜单/权限/定时任务 | 文件 | 业务数据 |
| --- | --- | --- | --- | --- | --- |
| （无行） | — | 从未安装 | 无 | 无 | 无 |
| `installing` | 过渡 | 正在安装 | 无 | 落位中 | 迁移中 |
| `disabled` | 稳定 | 已安装未启用 | 全部不生效 | 在 | 在 |
| `enabled` | 稳定 | 正常运行 | 全部生效 | 在 | 在 |
| `upgrading` | 过渡 | 正在升级（升级期间对外按停用处理） | 不生效 | 切换中 | 迁移中 |
| `uninstalling` | 过渡 | 正在卸载 | 不生效 | 移除中 | 保留 |
| `uninstalled` | 稳定 | 已卸载、数据保留 | 无 | 无 | **在** |
| `broken` | 稳定 | 上次动作失败且未能自动恢复，需人工处理 | 不生效 | 不确定 | 不确定 |

另有两个**不入库的派生结论**（由账本 + 磁盘 + 兼容性实时算出，只用于展示和拦截）：
- 「文件缺失」：账本为 `enabled`/`disabled` 但 `server/plugin/<app>/` 不存在（即 `contract.md` 的 `installation-files-missing`）；
- 「受阻」：见 3.2 启动自检。

### 4.2 状态迁移图

```mermaid
stateDiagram-v2
    [*] --> installing: install（验签+安装闸通过）
    installing --> disabled: 成功
    installing --> [*]: 失败且回滚干净（首次安装）
    installing --> uninstalled: 失败且回滚干净（重装，原有数据保留）
    installing --> broken: 回滚未完成

    disabled --> enabled: enable（兼容性+契约测试+依赖已启用）
    enabled --> disabled: disable（停用前检查通过）

    disabled --> upgrading: upgrade
    enabled --> upgrading: upgrade（记住原为 enabled）
    upgrading --> disabled: 成功（原为 disabled）
    upgrading --> enabled: 成功（原为 enabled）
    upgrading --> disabled: 失败且回滚干净（回到旧版本，一律落 disabled 待人确认后再启用）
    upgrading --> broken: 回滚未完成

    disabled --> uninstalling: uninstall
    uninstalling --> uninstalled: 成功（数据保留）
    uninstalling --> disabled: 失败且恢复
    uninstalling --> broken: 恢复未完成

    uninstalled --> installing: 重新安装（接管保留的数据）
    uninstalled --> [*]: purge（显式清理，强确认）

    broken --> disabled: recover 成功
    broken --> uninstalled: recover 判定文件已不可恢复
```

硬规则：

1. **卸载只能从 `disabled` 发起**。启用中的插件必须先停用（停用会跑「停用前检查」扩展点）。这样卸载流程本身不需要再处理在途请求。
2. **安装成功后落 `disabled`，不自动启用**，除非安装命令显式带 `--enable`（开发环境网页安装默认带，减少一步操作）。理由：`contract.md` 要求「安装与代码生效分离」。
3. **升级失败回滚后一律落 `disabled`**，即使升级前是启用的。失败后的环境需要人看一眼再放量；页面上给一个「重新启用」按钮，一步完成。
4. 有其他**已启用**插件在 `requires` 里依赖它时，禁止停用/卸载，提示里列出依赖方名称。`optional_requires` 不阻止。
5. 任何插件处于过渡态或 `broken` 时，宿主照常启动、照常服务，只是该插件不生效。

### 4.3 账本与申请表的结构变更

新增宿主迁移（PG 与 MySQL 各一套，各带回退；编号接 2.5 方案 A 之后的宿主序列，每份只做一条结构变更）：

| 迁移 | 内容 |
| --- | --- |
| `…_widen_plugin_state` | `ck_sand_system_plugin_state` 改为七值；存量 `installed` 行同一迁移内更新为 `enabled`（保持现有行为不变） |
| `…_add_plugin_resume_state` | `sand_system_plugin` 加 `resume_state varchar(16) NULL`（升级前是 `enabled` 还是 `disabled`） |
| `…_add_plugin_databases` | 加 `databases varchar(32) NOT NULL DEFAULT 'pgsql,mysql'`（安装时从清单写入，供启动自检在文件缺失时仍能判断） |
| `…_add_plugin_residue` | 加 `residue jsonb/json NULL`：卸载时写入保留下来的表名清单、行数快照、迁移命名空间与最后版本，供重装接管和显式清理使用 |
| `…_widen_lifecycle_source` | `ck_sand_system_lifecycle_request_source` 现为 `('official','upload')`，增加 `'cli'` |
| `…_widen_lifecycle_kind` | `ck_sand_system_lifecycle_request_kind` 增加 `plugin_enable`、`plugin_disable`、`plugin_purge` |
| `…_add_lifecycle_active_key` | 加 `active_key varchar(8) NULL` + 唯一索引 `uk_sand_system_lifecycle_request_active_key`：申请处于 `queued`/`running` 时写固定值 `'active'`，结束时置 `NULL`。两种库的唯一索引都允许多个 `NULL`，所以全库同时只可能有一条进行中的申请，由数据库保证，不靠应用层先查后插 |

迁移账本不改结构：`MigrationLedger` 已按 `(namespace, version)` 记账，插件用自己的 `app` 作命名空间（`MigrationCatalog` 的命名空间正则 `^[a-z0-9][a-z0-9\-]*$` 已容纳 `sand-ai`）。**插件用独立命名连接时，账本记在该连接所在库**（`NamedMigrationConnectionProvider` 已有此路径）。

所有读「已装插件」的地方统一改走 `PluginRegistry`，新增两个方法 `enabledApps(): list<string>` 与 `stateOf(string $app): ?string`；现有直接写 SQL `WHERE state = 'installed'` 的三处（`PackageOps::installedVersion()`、`MenuService::installedPlugins()`、`DbalPluginRegistry`）全部收口。

### 4.4 并发与锁

三层，从外到内：

| 层 | 机制 | 防什么 | 现有基础 |
| --- | --- | --- | --- |
| L1 申请唯一 | 4.3 的 `active_key` 唯一索引 | 两个人同时点安装；网页与 CLI 同时操作 | 现状是 `PackageOps::guard()` 先查后插，有竞态，替换掉 |
| L2 执行租约 | `Infra/Lock/DatabaseLeaseLock`，资源名 `plugin-lifecycle`（全局一把），带心跳续租和 `fenceToken` | 执行器进程崩溃后别的执行器接手；旧执行器「诈尸」后继续写 | `DatabaseLease` 已带 `fenceToken`；锁表由 `0009_create_lock` 建好 |
| L3 迁移锁 | `Infra/Migration/MigrationLock`（PG advisory / MySQL 命名锁），按连接加 | 插件迁移与宿主迁移、与另一个实例的迁移互斥 | 已有 |

约定：
- 加锁顺序固定 L1 → L2 → L3，释放反序。任何一层拿不到立即返回 `PLUGIN_BUSY`（409，「已经有别的安装或升级在进行，做完后再试」），不排队等待。
- 全局只允许一个生命周期动作同时进行（不做按插件分锁）。理由：契约收集 `ContractBuild::collectPlugins()` 是全局产物，两个插件并行安装会互相覆盖生成物；并行安装的收益极小。
- 执行器每写一次账本都带上 `fenceToken` 比较（`UPDATE … WHERE … AND fence_token = :mine`），租约已被别人接走的旧执行器写不进去。
- 心跳写 `sand_system_lifecycle_request.heartbeat_time`（列已存在）。超过 3 个心跳周期无更新的 `running` 申请由 `recover` 接管。
- CLI 通道同样先插入一条 `lifecycle_request`（`source='cli'`），这样网页能看到「命令行正在安装」，两条通道共用 L1。

### 4.5 安装与升级的执行顺序和原子回滚

执行器只有一个：`PackageExecutor`。在现有步骤里插入迁移阶段和状态写入：

```text
安装：
  编译闸 → 隔离复制 → 验签 → 检查 zip → 安装闸（含 3.1 兼容性）
  → L1/L2 加锁 → 账本置 installing → 文件 journal 开始
  → 解包暂存 → [恢复点检查] → 执行插件迁移（L3）
  → 落位 server/plugin/<app>/ → 契约收集 → kernel_api 契约测试
  → 账本置 disabled（或 enabled）→ journal 结束 → 释放锁 → 写审计 → 通知重载

升级：
  …同上到安装闸 → 加锁 → 账本置 upgrading（记 resume_state）
  → 解包暂存新版本 → 恢复点检查
  → 执行新版本中「先加」类迁移（文件头标 compatible）
  → 旧目录挪到 backup → 新目录落位 → 契约收集 → 契约测试
  → 账本写新版本号 + 恢复 resume_state → 清 backup → 结束
```

迁移放在落位**之前**：迁移失败时磁盘上的代码还是旧的（或还没有），不会出现「新代码配旧表」。迁移文件从暂存目录读取。

**失败回滚策略**（按失败发生的位置）：

| 失败点 | 文件 | 账本 | 数据库结构 | 结果状态 |
| --- | --- | --- | --- | --- |
| 迁移前 | 删暂存 | 回原值 | 未动 | 原状态 |
| 迁移中（PostgreSQL） | 删暂存 | 回原值 | 本份迁移在事务内自动回滚；已完成的前几份见下 | 见下 |
| 迁移中（MySQL） | 删暂存 | 回原值 | DDL 不可事务回滚，已执行的语句留在库里，由迁移意图日志 `MigrationJournal` 记为开放意图 | `broken`，需 `reconcile` |
| 落位/契约收集/契约测试失败 | journal 恢复旧目录（现有 `undoPlace()`） | 回原值 | 已执行的「先加」类迁移**保留不回退** | 安装→无行或 `uninstalled`；升级→`disabled`（旧版本） |

「已执行的迁移保留不回退」是有意的设计，依据是 `contract.md` 第 8.1 节 M-07：生产环境不执行回退脚本。它成立的前提是升级包里的迁移遵守 expand/contract：

- 标 `compatible` 的迁移（加表、加可空列、加索引）对旧代码无害，留在库里不影响回到旧版本运行；账本如实记录这些版本已应用，下次重试升级时直接跳过。
- 标 `breaking` 的迁移（删列、改类型、收紧约束）**不允许和使用它的代码在同一个版本里发**，必须晚一个版本。执行器在安装闸里检查：升级包含 `breaking` 迁移时，要求账本显示上一版本已稳定运行（不是从更老的版本跨级跳上来），否则拒绝并提示逐级升级。
- 首次安装失败的特例：新建的表都是空表，回滚时**允许**执行回退脚本把它们删掉（空表无数据可丢），做到失败后不留任何表。执行前逐表确认行数为 0，不为 0 则不删、转 `broken`。

开发/测试库（未编译构建且 `MigrationDownPolicy` 允许）可以用回退脚本做「升级→回退→再升级」验证，这是合并前门禁，不是生产路径。

**进程被杀的恢复**：`php tools/package-ops recover`（已有）扩展为三步对账：文件 journal（已有）→ 迁移意图日志（已有 `reconcile`）→ 账本过渡态。任一过渡态的行，按 journal 能恢复就恢复到原稳定态，不能就置 `broken` 并列出人工核查项。宿主启动时 `ExecutionAssemblyGuard` 发现过渡态行且对应租约已过期，只告警不自动恢复（自动恢复要写磁盘，不该在 web 进程启动路径里做）。

### 4.6 卸载：默认保留数据，显式清理强确认

拆成两个动作，两个入口，不能合并成一个带勾选框的按钮：

**卸载（软卸）**——默认且唯一的「卸载」含义：
- 做：移除 `server/plugin/<app>/`；账本置 `uninstalled`；扩展位覆盖挂起（现有 `PluginResidue::suspend()`）；契约重新收集；`residue` 列写入保留的表清单与行数。
- 不做：不删任何 `sand_<词干>_*` 表、不删迁移账本行、不删角色上绑定的该插件权限码（权限码因契约里已不存在而自然失效，重装后原样恢复）。
- 重装：`uninstalled → installing`，迁移执行器按账本从上次版本继续，数据原样接管。
- 页面文案：「卸载后，「{插件名}」的菜单和功能会消失，**已有的数据会保留**，以后重新安装可以接着用。」

**清理数据（purge）**——独立动作：
- 只能对 `uninstalled` 状态的插件发起（先卸载、再清理，两步之间可以隔任意长时间）。
- 生产（编译制品）只能走 CLI：`php tools/package-ops purge <app> --confirm=<app> --recovery-point=<备份标识>`；未编译构建的网页入口受「超管 + 二次验证」保护。注意：`contract.md` 把插件启停卸载列进二次验证（sudo）高危清单，但我在 `server/plugin/sandadmin/src/` 里没有找到二次验证的实现；在它落地前，网页入口不开放清理动作，只留 CLI（待拍板 4）。
- 强确认四件套：① 展示将删除的表清单和每张表行数（取自 `residue` 并现场复核）；② 要求手工输入插件标识；③ 要求提供恢复点（`RecoveryPointProvider`，拿不到拒绝执行）；④ 写审计（操作者、表清单、行数、恢复点）。
- 执行：按 `residue` 表清单逐表 `DROP TABLE`，表名必须匹配清单 `table_prefix`（`sand_<词干>_`），匹配不上的一张都不删；随后删除该命名空间的迁移账本行和 `sand_system_plugin` 行。不依赖插件包里的回退脚本（此时插件文件已经不在了）。
- `contract.md` 的「导出后删除」：清单 `uninstall.export_supported=true` 的插件由插件自己提供导出任务，1.0 内核只保证「保留」和「直接删除」两条路径，导出见减法表。

现有接口的修正：`POST /api/admin/v1/plugins/{code}/uninstall` 的 `purge_data` 参数作废（传 `true` 返回 422 并提示改用清理动作）；`PackageOps::apply()` 里「purge 即删账本行」的分支删除。

### 4.7 启用与停用

新增两条接口（进 `contract/openapi.yaml`，`x-permission: super`；二次验证落地后纳入其清单，见 4.6 的说明）：

```yaml
/api/admin/v1/plugins/{plugin_code}/enable:
  post: { operationId: pluginsEnable,  x-handler: 'Sandadmin\Http\PackageController::enable',
          x-error-codes: [PLUGIN_NOT_FOUND, PLUGIN_NOT_INSTALLED, PLUGIN_BUSY, PLUGIN_DATABASE_UNSUPPORTED,
                          PLUGIN_DATABASE_VERSION_LOW, PLUGIN_DATABASE_EXTENSION_MISSING, PLUGIN_DEPENDENCY_UNMET,
                          PLUGIN_CONTRACT_CONFLICT] }
/api/admin/v1/plugins/{plugin_code}/disable:
  post: { operationId: pluginsDisable, x-handler: 'Sandadmin\Http\PackageController::disable',
          x-error-codes: [PLUGIN_NOT_FOUND, PLUGIN_NOT_INSTALLED, PLUGIN_BUSY, PLUGIN_DISABLE_BLOCKED] }
```

这两个动作**在编译制品（生产）里可用**，其余生命周期接口在生产保持不可用（与 `PackageGate` 现有口径一致，需要给启停单开一个不受 `compiled()` 拦截的判定）。

启停是纯账本动作，不动文件、不跑迁移、不重新生成契约产物，因此可以即时生效：

- 插件路由在进程启动时已按「文件在场」全部注册（`plugin-routes.generated.json`）。每条插件路由的入口 `PluginHttpEntry::callback()` 增加一步：查进程内的启用集合，不在集合内直接返回 404 `PLUGIN_DISABLED`（「这个功能目前没有启用」）。
- 启用集合由 `PluginRuntimeState` 持有：进程内缓存，按 5 秒 TTL 从 `sand_system_plugin` 重读（一条小表查询）；执行启停的那个进程立即刷新自己。最坏情况下 5 秒内全实例一致。仓内目前没有跨进程的失效广播机制（我在 `src/` 里没找到），所以 1.0 只靠 TTL，不为此新造广播；即时广播进减法表。5 秒是自定值，须 1.0 压测确认该查询对 P95 无可见影响。
- 菜单：`MenuService::pluginItems()` 改读 `enabledApps()`。权限树、定时任务、搜索来源、通知来源、工作台卡片等扩展位：`ExtensionResolver` 统一按启用集合过滤。
- 停用前先调「停用前检查」扩展点（`Domain/Plugin/UserDisableCheck` 一族已有契约），有阻断原因则返回 `PLUGIN_DISABLE_BLOCKED` 并展示原因。
- 停用后该插件的定时任务不再被认领；已在执行的任务跑完为止，不强杀。

### 4.8 网页通道与 CLI 通道收敛

| 现状问题 | 处理 |
| --- | --- |
| `PackageOps::CATALOG` 写死 `flow` | 改读仓根 `catalog.json`（经 `SourceHash` 校验），条目字段按 `packaging.md` 第 4 节；现 `catalog.json` 条目还是 0.x 的 `host_min` 写法，1.x 条目用 `kernel_api_min/max` + `databases` |
| `PackageOps::advance()` 靠前端轮询推进假进度 | 删除。申请由独立生命周期进程认领后调用 `PackageExecutor`，阶段和进度由执行器真实写入 |
| `PackageOps::apply()` 直接改账本 | 删除。账本只由执行器经 `PluginRegistry` 写 |
| `statusBody()` 写死 `1.1.0`→`1.2.0` 和更新说明 | 系统升级不在本稿范围，但同属演示实现，1.0 发布前必须要么接真、要么在界面上隐藏，不能把假数据发给用户（列入第 9 节安全关） |
| `signature_verified` 固定 `false` | 改为取执行器真实验签结果 |

独立生命周期进程：在 `server/plugin/sandadmin/config/process.php` 增加一个 `lifecycle_worker`（`count=1`），只在未编译构建且 `SAND_PACKAGE_OPS=1` 时启动；它是唯一会解包和执行迁移的进程，web 进程永不解包（`packaging.md` 第 5 节硬条件）。

### 4.9 生命周期验收用例（S2 完成判据）

每条在 PG 15、PG 17、MySQL 8.4 三个环境各跑一遍，用一个带 2 份迁移的测试插件 `sand-probe`（双库）和一个仅 PG 的 `sand-probe-pg`：

1. 安装 → `disabled` → 启用 → 菜单出现、接口 200 → 停用 → 5 秒内接口 404、菜单消失 → 再启用恢复。
2. 两个终端同时安装同一个包：一个成功，另一个立即得到 `PLUGIN_BUSY`，库里只有一条申请记录。
3. 安装过程中在「迁移后、落位前」`kill -9` 执行器 → `recover` 后状态回到无行、无残留表、无残留目录。
4. 从 1.0.0 升级到 1.1.0（含 1 份 `compatible` 迁移），在契约测试阶段注入失败 → 回到 1.0.0 `disabled`，新列保留，重新启用后 1.0.0 功能正常；再次升级成功且该迁移被跳过。
5. 卸载 → 表与数据仍在 → 重装 → 数据可见。
6. 清理：未输入插件标识拒绝；无恢复点拒绝；正确确认后表被删、账本行消失。
7. MySQL 宿主安装 `sand-probe-pg`：四个阶段全部被拦，零落库零落盘（3.3 节用例）。
8. 插件 A 依赖 B：B 启用中时停用 B 被拒并列出 A。
9. 手工删掉 `server/plugin/sand-probe/` 后重启：宿主正常启动、能登录，插件页显示「文件缺失」。
10. 零插件宿主全流程：能装、能登、能管（`packaging.md` 第 8 节第 1、6 条）。

---

## 5. 多插件前端路由、菜单、权限与界面扩展自动聚合

目标：`sand-ai`、`sand-workflow`、`sand-spatial`、`sand-oa` 同时存在时，装上即生效、停用即隐藏，宿主仓库里人写的文件一个都不用改。

### 5.1 总体做法：代码构建期收集，可见性运行期下发

| 关注点 | 谁决定 | 何时生效 | 机制 |
| --- | --- | --- | --- |
| 插件页面代码是否在前端包里 | 构建 | 安装/升级后的一次前端构建 | `collect-plugin-pages.mjs`（已有，需补强） |
| 插件是否可见、可进入 | 后端账本 | 即时（≤5 秒） | 新接口 `/api/admin/v1/plugins/runtime` + `/me/menus` |
| 菜单 | 插件 `manifest.menus` | 即时 | `MenuService::pluginItems()`（已有） |
| 后端路由 | 插件 `contract/openapi.yaml` | 安装后重载；启停即时 | `ContractBuild` 生成 + `PluginHttpEntry` 启用判定 |
| 权限码与权限树 | 插件契约片段的 `x-permissions`、`x-permission-tree` | 安装后重载；启停即时过滤 | `ContractBuild` 聚合进 `PermissionRegistry` |
| 界面扩展位（卡片、面板） | 插件前端 `PluginModule.slots` | 同页面代码 | 5.4 |

「零手改宿主文件」的精确含义：宿主仓库中**受版本管理的、人写的文件**不因装卸插件而变化。会变化的只有三类生成物，全部由工具产生并有哈希守卫：`plugin-routes.generated.json` 与三张注册表、`admin-web/src/api/v1/contract.generated.ts`、`admin-web/src/plugins/<app>/`（收集产物）。其中 `src/plugins/<app>/` 应加入 `.gitignore`（现在仓里提交了一个示例 `sand-hello`，应挪到 `admin-web/src/test/fixtures/` 或只在测试里收集）。

### 5.2 前端注册表改造

`admin-web/src/plugins/registry.ts` 的 `PluginModule` 扩展为：

```ts
export interface PluginModule {
  code: string;
  /** 与后端 manifest.version 一致，由收集脚本写入，用于前后端版本核对。 */
  version: string;
  routes: RouteObject[];
  permission?: string | string[];
  locales?: Record<string, Record<string, unknown>>;
  /** 界面扩展位贡献，键为扩展位名。 */
  slots?: Partial<Record<PluginSlotName, PluginSlotContribution[]>>;
}

export interface PluginSlotContribution {
  /** 全局唯一：`<plugin-code>:<name>`，注册表按它去重并拒绝跨插件覆盖。 */
  key: string;
  permission?: string | string[];
  /** 懒加载组件；props 类型由各扩展位定义，注册处用 zod 校验运行期入参。 */
  load: () => Promise<{ default: ComponentType<Record<string, unknown>> }>;
  sort?: number;
}
```

新增运行期启用清单（后端 `HostReadController`，`x-permission: authenticated`）：

```json
GET /api/admin/v1/plugins/runtime
{ "items": [ { "code": "sand-ai", "version": "1.0.0", "state": "enabled", "blocked_reason": null },
             { "code": "sand-oa", "version": "0.3.0", "state": "enabled", "blocked_reason": null } ] }
```

只返回已启用的插件；对非超管不返回未启用插件的任何信息。

前端新增 `usePluginRuntime()`（React Query，`staleTime` 30 秒，窗口聚焦时重取），所有消费方经它过滤：

| 消费方 | 现状 | 改为 |
| --- | --- | --- |
| `PluginHostPage` | 用「菜单树里有没有 `plugin:<code>` 节点」推断是否已安装 | 直接查启用清单。菜单推断在「插件没声明菜单」或「用户对所有菜单都无权限」时会误判 |
| 侧栏 | 后端 `/me/menus` 已按权限下发 | 不变；后端改按启用集合出菜单 |
| 扩展位渲染 | 无 | `<PluginSlot name="…">` 只渲染「已启用 + 有权限」的贡献 |
| 路由 | `/plugin/:pluginCode/*` 统一挂载 | 不变。四个插件各占 `/plugin/<code>/`，天然不冲突 |

四种不一致情形的界面表现（都不白屏）：

| 情形 | 表现 |
| --- | --- |
| 后端已启用，前端包里没有这个插件（装了后端但没重新构建前端） | 菜单照常出现；进入后显示「这个功能的页面还没有随系统一起发布，请联系负责部署的人重新发布前端」。超管在插件管理页看到同样提示 |
| 前端包里有，后端未启用 | 不出菜单；直接敲地址显示「这个功能目前没有启用」 |
| 前后端版本不一致 | 可以使用；超管在插件管理页看到「页面版本（x）与后台版本（y）不一致，建议重新发布前端」 |
| 插件模块加载抛错 | 由 `PluginHostPage` 外包一层错误边界，显示可重试的错误页，不影响宿主外壳和其他插件 |

`registry.ts` 现在用 `import.meta.glob(..., { eager: true })`，四个插件的入口都会进首屏包。改为入口文件保持 `eager`（入口只含路由表和懒加载引用，很小），并在 `sandadmin1x-frontend` 规范里要求插件入口**不得**静态导入页面组件；`tools/sand-plugin-check.php` 加一条检查。

### 5.3 收集脚本补强

`admin-web/scripts/collect-plugin-pages.mjs` 现在「只增与覆盖，不删」，卸载后的插件页面会永久留在前端包里。改为：

1. 目标目录 `src/plugins/<app>/` 每次先清空再复制（以 `server/plugin/` 下实际存在的插件目录为准）；
2. 写出 `src/plugins/.collected.json`：`[{code, version, sha256}]`，供构建产物内嵌和版本核对；
3. 复制前校验：入口文件存在且路径与 `manifest.frontend.entry` 一致；前端依赖只引用宿主 `package.json` 已有的包（`contract.md` 第 9 节白名单要求）；不合格的插件跳过并在构建输出里明确报出，不让一个插件的错误拖垮整个构建；
4. `../server/plugin` 不存在时安静退出的行为保留（前端可脱离后端开发）。

### 5.4 界面扩展位与 A2UI 卡片

1.0 开放的扩展位（名字固定，新增扩展位算 `kernel_api` 次版本变更）：

| 扩展位 | 宿主/提供方 | 用途 | 1.0 |
| --- | --- | --- | --- |
| `workbench.card` | 宿主工作台 | 首页卡片。后端已有 `Domain/Plugin/WorkbenchCard` 扩展位，前端补渲染点 | 做 |
| `settings.panel` | 宿主系统设置 | 插件设置面板。后端已有 `SettingsCategory` | 做 |
| `personal.panel` | 宿主个人中心 | 后端已有 `PersonalSettingsCategory` | 做 |
| `ai.card` | **`sand-ai` 提供** | 其他插件往 AI 对话里放自定义卡片 | 做（由 `sand-ai` 实现渲染点） |

`ai.card` 的工作方式：`sand-workflow` 想让智能体回复里出现「审批单卡片」，它在自己的 `PluginModule.slots['ai.card']` 里登记 `key: 'sand-workflow:approval'`；`sand-ai` 的 A2UI 渲染器遇到组件类型 `sand-workflow:approval` 时，到宿主注册表里按 key 取组件渲染。约束：

- A2UI 内置组件白名单仍由 `sand-ai` 自己的校验器把关（后端 `A2UiValidator` + 前端 `validate.ts`）；带插件前缀的类型只有在「该插件已启用 + 已登记该 key」时才合法，否则渲染为占位文字「这张卡片需要先启用「{插件名}」」。
- 卡片组件拿到的数据由后端先按该卡片登记的 JSON Schema 校验（`sand-ai` 的 `AiToolRegistry` 登记工具时一并登记卡片 schema），前端组件入口再用 zod 校验一次。卡片内不执行任意脚本、不渲染未消毒的 HTML。
- 跨插件只通过注册表的 key 关联，`sand-workflow` 不 import `sand-ai` 的源码，`sand-ai` 也不 import `sand-workflow`。`sand-ai` 没装时，这些登记是惰性数据，不产生任何效果。

扩展位名称登记在 `kernel-api-surface.json` 的 `frontend_slots` 段；`ai.card` 这类由插件提供的扩展位登记在提供方的清单 `frontend.slots` 里，使用方在 `optional_requires` 声明对提供方的版本区间。

### 5.5 权限码聚合

- 每个插件在自己的契约片段里声明 `x-permissions` 和 `x-permission-tree`（模板 `tools/plugin-templates/contract/openapi.yaml.tpl` 目前只有 `x-permissions`，补上权限树示例）。`ConflictCheck` 已对路由路径、权限码、错误码、工具名查重，撞名直接失败。
- 权限码域段强制等于 `sand_<词干>`（`ConflictCheck` 已有词干表 `plugin_stems`），四个插件的码天然不撞：`sand_ai:*`、`sand_workflow:*`、`sand_spatial:*`、`sand_oa:*`。
- 角色权限配置页的权限树按启用集合过滤：停用插件的节点不显示，但角色上已有的绑定保留，重新启用后原样生效。
- `admin-web/src/layouts/menuTree.tsx` 里「菜单 key → 权限码」的硬编码映射表只保留宿主自己的；插件菜单的权限码来自后端菜单节点（`manifest.menus[].permission`），前端不再维护任何插件相关的映射。

### 5.6 多插件同时存在的验收

用四个占位插件（`sand-ai` 真件 + 三个由 `tools/sand-plugin-init.php` 生成的 `sand-workflow`、`sand-spatial`、`sand-oa` 骨架）：

1. 依次安装四个并各构建一次前端 → 侧栏出现四个目录，`git status` 显示宿主仓库受版本管理的人写文件零变更。
2. 停用 `sand-oa` → 不重新构建，5 秒内侧栏目录消失、地址直达显示未启用、角色权限树不含 `sand_oa`。
3. `sand-workflow` 登记一张 `ai.card`；停用 `sand-ai` 后 `sand-workflow` 自身页面完全正常。
4. 故意让两个插件声明同一个权限码 → 第二个安装在契约收集阶段失败并回滚，提示里写明是哪两个插件撞了哪个码。
5. 四个插件全装时首屏 JS 体积相对零插件宿主的增量 ≤ 每插件 5 KB（gzip，入口文件）；该数字为自定目标，须首次构建实测后定稿。

---

## 6. Packagist 发包（`vendor/`）与本地 `plugin/` 双模

### 6.1 两种模式互斥，不做优先级覆盖

| | 模式 L：本地模式（现状） | 模式 V：发包模式 |
| --- | --- | --- |
| 内核位置 | `server/plugin/sandadmin/` | `server/vendor/supdger/sandadmin-kernel/`（包名为建议，待拍板 5） |
| 类加载 | 宿主 `server/composer.json` 的 `"Sandadmin\\": "plugin/sandadmin/src/"` | 内核包自己的 `composer.json` 声明 `autoload`；宿主 `composer.json` 只有一行 `require` |
| 谁用 | 主仓开发、从主仓克隆部署 | `composer create-project` 出来的项目、把 SandAdmin 当依赖的业务项目 |
| 业务插件位置 | `server/plugin/<app>/` | `server/plugin/<app>/`（**两种模式下都一样**） |

铁律对应关系：内核只有在真正发布到 Packagist 且写进 `server/composer.json` 之后才出现在 `vendor/`；业务插件（`sand-ai` 等）1.0 只走 zip + `package-ops`，一律在 `server/plugin/`，不进 `vendor/`。

**不用 Composer path 仓库把 `plugin/sandadmin` 软链进 `vendor/`**。它技术上能让两种模式「看起来一样」，但等于把未发包代码放进了 `vendor/`，违反目录铁律，而且会制造「改的是 vendor 里的文件」的错觉。

### 6.2 防止双份类冲突

1. **启动守卫**：`Bootstrap/` 下新增 `KernelLocationGuard`。启动时检查：`server/plugin/sandadmin/src/` 与 `vendor/` 中的内核包同时存在 → 拒绝启动，报「系统核心同时存在两份（列出两个路径），请删除其中一份后再启动」。不做「谁优先」的静默选择，因为两份版本不同时静默选择一定会出隐蔽问题。
2. **单一路径解析器**：新增 `Sandadmin\Infra\KernelPaths`，是全仓唯一知道「内核在哪、宿主在哪」的地方：

   | 方法 | 模式 L | 模式 V |
   | --- | --- | --- |
   | `kernelRoot()` | `server/plugin/sandadmin` | `Composer\InstalledVersions::getInstallPath(包名)` |
   | `hostRoot()` | `base_path()` | `base_path()` |
   | `pluginDir()` | `config('app.plugin_dir')` | 同左 |
   | `hostContract()` | `<仓根>/contract/openapi.yaml` | `kernelRoot()/contract/openapi.yaml` |
   | `kernelMigrations()` | `kernelRoot()/database/migrations` | 同左 |
   | `generatedDir()` | 见 6.3 | 见 6.3 |

   需要改掉的硬编码（已核实存在）：`PackageOps::__construct()` 的 `dirname(__DIR__, 6)`；`MigrationCommand` 的默认 `$serverRoot . '/plugin/sandadmin/database/migrations'`；`ContractBuild` 里成串的 `server/plugin/sandadmin/...` 产物路径和 `if ($app === 'sandadmin') continue;`；`tools/package-ops` 的 `require __DIR__ . '/../server/vendor/autoload.php'`。
3. **插件命名空间保留字**：安装闸拒绝任何 `manifest.namespace` 以 `Sandadmin\`、`Webman\`、`Workerman\`、`support\`、`app\` 开头的插件；拒绝 `app` 为 `sandadmin` 的插件；同一 `namespace` 被两个已装插件声明时拒绝后装者。
4. **业务插件重复**：同一个 `app` 只允许存在于一个位置。1.0 只有 `server/plugin/` 一个位置，所以重复只可能是目录名与清单 `app` 不一致，安装闸已保证目录名 = `app`。

### 6.3 生成物放哪（发包模式下 `vendor/` 不可写）

现在 `ContractBuild` 把聚合后的注册表写进 `server/plugin/sandadmin/src/Contract/Generated/*.php`，也就是写进内核源码目录。发包后内核在 `vendor/`，不许改。

拆成两层：

- **内核自带层**：只含宿主自身契约生成的注册表，随内核包发布，不可变。
- **宿主聚合层**：宿主契约 + 已装插件契约的合并结果，写到宿主可写目录 `server/config/plugin/sandadmin/assembly/`（`routes.json`、`permissions.php`、`errors.php`、`mcp-tools.php`，PHP 文件均为 `return [...]` 的纯数组）。运行期注册表类先读聚合层，聚合层不存在（零插件）时读内核自带层。

选 `config/` 的理由：这是 Webman 约定的宿主配置位置，Composer 装基础插件时本来就往 `config/plugin/<包>/` 发布配置（`server/composer.json` 已挂 `support\Plugin::install` 钩子）；生成物本质上是「这台宿主装了哪些插件」的装配配置。现有 `Bootstrap/ContractIntegrityGuard` 的哈希守卫改为校验聚合层。两种模式统一用这个位置，模式 L 也不再写内核源码目录。

这是对现有产物位置的调整，涉及 `ContractBuild`、三个注册表类、`contract-build --check` 门禁，归入内核硬代码包（第 10 节 N4）。

### 6.4 配置键

现在有 31 个 PHP 文件用 `config('plugin.sandadmin.…')` 读内核配置，这依赖内核是 `plugin/sandadmin/` 下的应用插件。发包后 Webman 基础插件的配置键是 `plugin.<厂商>.<包>.…`，键名会变。

处理：内核包发布配置时目标目录固定为 `server/config/plugin/sandadmin/`（在包的安装脚本里指定，不用默认的厂商/包两级目录），键名保持 `plugin.sandadmin.*` 不变，31 处读取零改动。模式 L 下配置仍在 `server/plugin/sandadmin/config/`。两处同时存在同名配置时由 `KernelLocationGuard` 一并拦下。

### 6.5 资源发现规则汇总

| 资源 | 发现规则 | 冲突处理 |
| --- | --- | --- |
| 内核类 | 两种模式二选一 | 两份并存 → 拒绝启动 |
| 内核配置 | 模式 L：`server/plugin/sandadmin/config/`；模式 V：`server/config/plugin/sandadmin/` | 并存 → 拒绝启动 |
| 宿主迁移 | `KernelPaths::kernelMigrations()` | — |
| 业务插件 | 只扫 `KernelPaths::pluginDir()` 的一级子目录，且必须有 `manifest.json` 且账本有行；目录在、账本无行 → 不加载并告警 | 目录名 ≠ `manifest.app` → 不加载 |
| 插件迁移 | `<插件目录>/<manifest.migrations.directories[驱动]>` | 驱动无对应目录 → 兼容性拦截 |
| 插件前端 | `<插件目录>/plugin-web/<app>/` | 入口缺失 → 跳过并报出 |
| 聚合产物 | `server/config/plugin/sandadmin/assembly/` | 哈希不符 → `ContractIntegrityGuard` 拒绝启动 |

### 6.6 1.0 做到哪

1.0 交付模式 L 为默认，并证明模式 V 可行：CI 增加一个任务，把内核打成 Composer 包放进本地 artifact 仓库（仅测试用，不是发布），用一个空 Webman 宿主 `composer require` 后跑安装向导 + 冒烟 + 安装 `sand-probe`。真正推到 Packagist 的动作放在 1.0 正式 tag 时做一次。业务插件经 Packagist 分发放 1.1（见减法表）。


=== RUN COMPLETE ===
