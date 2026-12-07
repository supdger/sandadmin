# SandAdmin

SandAdmin 1.x 是基于 Webman/Workerman 常驻内存模型的 PHP 企业后台框架。本仓包含宿主后端、1.x 管理端前端、插件目录与工程门禁；目标是在安全、稳定、性能和 AI 开发闭环上对标一流后台框架，而不是沿用 0.x 的双前端、双安装器形态。

> **版本状态**：1.x 仍在开发与验证中，尚未形成 1.0 稳定性承诺。仓库同时保留退役中的 0.x 兼容载荷；本文、 [DEPLOYMENT.md](DEPLOYMENT.md) 与 [SUPPORT.md](SUPPORT.md) 写的是 1.x 目标口径。涉及实际发布的版本能力与已验证范围，以对应 Release、CHANGELOG 和发布验收证据为准。

## 仓库结构

| 路径 | 1.x 口径 |
| --- | --- |
| `server/src/` | 1.x 内核权威源码（应用、契约、领域、HTTP、基础设施、模块、任务） |
| `server/app/` | Webman 宿主薄壳与进程装配 |
| `server/database/migrations/` | 宿主迁移；由统一迁移执行器按账本执行 |
| `web/` | 唯一 1.x 管理端前端（React 19 + Semi Design），插件前端构建期集成 |
| `server/plugin/` | Composer 或插件安装产生的运行目录，不是源码权威 |
| `contract/` | OpenAPI 与接口约定权威来源 |
| `catalog.json` | 可选插件目录元数据；1.x 契约以 `kernel_api` 区间为准 |
| `sandadmin-artd/` | 退役中的 0.x Vue3 前端，不接收新页面 |
| `supdger/sand-core` | 旧兼容层（legacy），不接收新功能 |
| `supdger/sand-package` | 下线中的旧安装器，能力收进内核 PackageOps |

## 能力与边界速览

| 能力 | 1.x 口径 | 当前边界 |
| --- | --- | --- |
| 身份与权限 | 内核统一管理后台账号、会话、角色、权限码与数据权限 | 产品用户体系归 SandIAM，不进内核 |
| 插件体系 | 内核 PackageOps 管生命周期、签名、依赖、契约冲突与启停 | 生产环境只查看/启用/停用；安装和升级走离线包 + CLI |
| 数据库 | PostgreSQL 15+ 与 MySQL 8.4 LTS+ 双库写法，统一连接、迁移和编号规则 | 不支持更低版本；SQLite 不进服务端；分布式数据库暂不承诺 |
| 异步任务 | 任务队列、定时任务、通知与审计归内核 | 工作流引擎不进内核，SandWorkflow 是独立插件 |
| AI 能力 | SandAI 是 1.x 内置 AI 能力，经框架 MCP 与权限审计边界接入 | SandAI 不需要也不支持 MySQL；宿主为 MySQL 时须另接 PostgreSQL 给 SandAI，否则仅该能力不可用 |
| 前端 | `web/` React 19 + Semi Design 单栈，插件前端随构建期集成 | `sandadmin-artd/`、Element Plus、Arco Design 和在线发布前端源码均退役 |
| 可观测与安全 | 结构化日志、请求号、健康检查、限流、密钥、插件签名与审计是 1.x 基线 | 未压测、未演练、未审计通过前不作为生产稳定性承诺 |

## 明确不支持

1.x 文档先把边界写死，避免误用：

- 不支持框架内核多租户、分库分表、分布式事务或跨库数据搬运；租户路由等接口只为以后独立多租户版本留口。产品侧租户隔离归 SandIAM/产品实现。
- 不支持分布式数据库、PostgreSQL 15 以下、MySQL 8.4 LTS 以下或服务端 SQLite。
- 不支持第二套数据访问栈；新代码只走内核 DBAL 仓储层，think-orm/Eloquent 随旧面退役。
- 不支持生产网页安装/升级插件、网页终端、上传 zip 后执行包内任意 PHP/SQL、生产实例在线拉包。
- 不支持插件直写 `sand_system_*` 内核表、插件自带登录/权限/用户体系、绕过扩展点隐式登记菜单或权限。
- 不支持“装上立刻跑任意代码”的热重载插件模型；安装动作与代码生效分离，经重启/发布流程生效。
- 不在内核内置商业许可管理功能；该能力归 SandLicense 插件。MIT 是软件版权许可证，不是商业许可管理系统。
- 不支持公共 Composer 基础包发布链；插件 SDK 由宿主内核随版本提供。
- 不支持代码生成器、开发免登录或开发发信驱动进入生产包。
- 不支持生产会话、缓存、文件存储使用 file/本机驱动；唯一例外是显式声明 `SANDADMIN_INSTANCES=1` 的单机文件存储，且升多实例前必须换共享存储。
- 机器令牌不能直接执行高危动作；高危写一律生成待确认请求，由人按 sudo/再验证流程批准。
- 不支持第二本迁移账本、插件私有迁移执行器、int 时间戳或 `*_at` 时间列命名；业务代码不支持 `SELECT *` 和非 `fieldMap` 白名单字段读写。
- 前端不再调用 `/core`、`/tool` 旧路由；1.x 接口以 OpenAPI 契约和 v1 路由为准。
- 不支持 `sandadmin-artd/` 继续承接新页面，也不支持 zip 内拷贝 `sandadmin-artd/` 目录树作为 1.x 插件前端发布方式；替代方式是插件自带 `web/` 前端源并由宿主构建期收集。

更完整的部署边界、替代方案与升级纪律见 [DEPLOYMENT.md](DEPLOYMENT.md)。

## 运行要求

- PHP >= 8.4（`server/composer.json` 的平台约束）；
- PostgreSQL 15+ 或 MySQL 8.4 LTS+；
- 前端构建使用 Node.js 与 pnpm，版本以 `web/package.json`、CI workflow 与 [web/README.md](web/README.md) 为准；
- Redis 只在会话、缓存或限流实际选择 Redis 驱动时必需；
- 生产部署必须显式配置环境、密钥、发号器节点、站点源、可信代理与实例数，见 [DEPLOYMENT.md](DEPLOYMENT.md)。

前端本地开发常用命令：

```bash
cd server && composer install
cd ../web && pnpm install --frozen-lockfile
pnpm dev
```

以上命令只覆盖依赖安装和前端开发服务。后端启动、数据库准备、安装令牌、生产配置和升级回退步骤统一按 [DEPLOYMENT.md](DEPLOYMENT.md) 执行。

## 插件开发与分发

- 插件开发先看 `.agents/skills/sandadmin1x-plugin/references/contract.md` 与 `packaging.md`，再看根目录 `catalog.json` 的登记形态；不要再看 sand-package 的旧安装器文档。
- 插件是独立仓库、zip 分发、catalog 元数据登记、真实签名校验的功能包。zip 内禁止 `vendor/`、`node_modules/`、`install.sql`/`update.sql`/`uninstall.sql` 和“解包即执行”入口。
- 1.x 插件后端源码放 `server/`、前端源码放 `web/`；宿主前端构建期收集插件前端。历史上 `extra.sandadmin.frontend-path` 指向 `sandadmin-artd`、`sand-publish` 复制前端源码、zip 内携带 `sandadmin-artd/` 目录树的约定都属于 0.x 退役兼容链，不用于新插件。
- 插件兼容性按 `kernel_api_min` / `kernel_api_max` 语义化区间声明；旧 `host_min` 单版本号只是 0.x 目录兼容字段，不是 1.x 契约目标。

## 文档入口

- [部署与不支持边界](DEPLOYMENT.md)
- [支持周期与弃用政策](SUPPORT.md)
- [安全漏洞报告](SECURITY.md)
- [发布验收清单](RELEASE-CHECKLIST.md)
- [后端说明](server/README.md)
- [前端说明](web/README.md)
- [AI 开发入口](AGENTS.md)

## 来源与许可证

本仓及 1.x 自有插件许可证统一为 MIT；上游 SaiAdmin、Art Design Pro 与其他第三方组件保留各自版权、许可证与 NOTICE 要求。SandAdmin 是衍生自 SaiAdmin 6.x 的独立维护项目，不是 SaiAdmin 官方发行版。完整说明见 [LICENSE](LICENSE) 与 [NOTICE](NOTICE)。
