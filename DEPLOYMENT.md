# SandAdmin 1.x 部署与不支持边界

本文写给准备部署、升级或验收 SandAdmin 1.x 的维护者。它只写 1.x 目标口径；当前仓库仍在 0.x 向 1.x 过渡，任何具体 Release 的已验证范围以该 Release 的验收证据为准。本文不授权跳过备份、签名检查、迁移门禁或生产安全开关。

> **目标态提醒**：后文用部署操作语气写 1.x 边界，不代表当前过渡工作树已经全部实现或验证这些能力。凡与当前 Release 证据不一致的地方，以 Release Notes、配置自检结果和发布验收材料为准；没有把目标态当成当前生产承诺。

## 1. 支持矩阵

| 组件 | 1.x 支持下限 | 说明 |
| --- | --- | --- |
| PHP | 8.4 | 与 `server/composer.json` 的 `php` / `config.platform` 约束一致 |
| PostgreSQL | 15+ | 服务端支持库之一；自营生产可优先选 PostgreSQL，但不改变框架双库口径 |
| MySQL | 8.4 LTS+ | 老板 2026-11-19 定案；MySQL 8.0 系列已停官方支持，低于 8.4 不属于支持范围 |
| Redis | 启用时建议 8.2+ | 会话、缓存或限流任一选择 Redis 驱动时才必需；未选择时 readiness 不把 Redis 当依赖；低于建议版本不算已验证支持组合 |
| Node.js / pnpm | Node 24 LTS / 以 `web/package.json` 为准 | 只用于构建和开发 `web/`，不是 PHP 服务运行时依赖；pnpm 精确版本看 `packageManager` 字段 |
| 操作系统 | 以实际验证为准 | CI 在 Linux 上执行；其他系统不能仅凭本文声明为已验证 |

不支持的部署依赖：PostgreSQL 15 以下、MySQL 8.4 LTS 以下、服务端 SQLite、分布式数据库、未验证的兼容代理层。MySQL 8.0.x 即使能连接，也不属于支持矩阵，安装/升级检查应按不满足下限处理。

## 2. 能力边界与替代方案

| 不直接支持 | 原因 | 1.x 替代方案 |
| --- | --- | --- |
| 框架内核多租户 | 1.x 框架本身单租户；多租户将来是独立版本 | 产品侧租户经 SandIAM 令牌与产品侧数据边界隔离；框架只保留租户路由/分片接口，不开启功能 |
| 分库分表、分布式事务、跨库搬运 | 首期单库 + outbox 已覆盖设计目标，分布式方案会引入不可控复杂度 | 需要扩容时走预留路由接口和后续版本；不要用业务代码自行拼跨库事务 |
| 分布式数据库 | 双库写法不等于支持分布式数据库语义 | 使用受支持的 PostgreSQL/MySQL 单库、主从与备份体系；有量再评审专门方案 |
| 生产网页安装/升级插件 | 网页解包执行是供应链和 RCE 高风险面 | 生产只查看/启用/停用；安装/升级在构建或维护环境用离线包 + CLI |
| 网页终端或执行包内任意 PHP/SQL | 与上游公开风险面同源 | 插件迁移交声明式文件序列，由内核迁移执行器统一执行 |
| 插件自带账号、登录、权限体系 | 会绕开内核会话、权限码、数据权限和审计 | 后台身份只走内核会话与 v1 权限码；产品身份走 SandIAM |
| 宿主侧组织管理员 | 1.x 宿主单组织，授权面没有这个角色 | 租户管理员只存在于 SandIAM/产品侧 |
| 内核内置商业许可管理 | 商业许可是业务域能力，不是内核职责 | 由 SandLicense 插件承接；内核只提供插件、审计与密钥边界 |
| 插件热重载执行任意代码 | 安装即执行无法审计、难以回滚 | 安装动作与代码生效分离，经重启/发布流程生效 |
| 插件直写内核表或 SQL 插菜单 | 破坏内核账本和授权边界 | 菜单、权限、任务、搜索等只走 ExtensionManifest 扩展点声明 |
| 在线发布插件前端源码 | 运行期向前端目录写源码不可审计、不可回滚 | 插件随包携带 `web/` 前端源，宿主 `web/` 构建期收集编译 |
| 生产 file/本机驱动 | 多实例下会话、缓存、文件会分裂 | 会话/缓存/限流用 Redis 或数据库驱动；文件共享存储。显式 `SANDADMIN_INSTANCES=1` 的单机才允许本机文件存储例外 |
| 开发免登录、开发发信驱动进生产 | 会形成绕过认证和验证码的通道 | 只在开发构建存在；生产构建剔除，生产检出拒绝启动 |
| 代码生成器 | 1.x 目标是安全、稳定、AI 和执行效率，不做脚手架生成业务代码 | 用示例插件、OpenAPI 契约、项目 skill 和 AI 开发闭环 |
| `/core`、`/tool` 旧前端调用与旧路由 | 旧路由夹杂鉴权与安装器语义，不是 1.x 契约面 | 使用 OpenAPI 派生的 v1 路由、权限码和错误契约 |
| `SELECT *`、非白名单字段读写 | 容易把列变更扩散成接口事故，也不利于审计和脱敏 | 仓储层显式 `fieldMap` 白名单和参数绑定 |
| 上游装饰性示例组件与演示数据 | 横幅、彩蛋、示例图表等无业务消费方，会增加前端维护面 | 不迁移；业务页面按 1.x 设计规范实现，web/ 已有 MSW 方案 |

## 3. 插件数据库口径

- 框架代码默认要求同时兼容 PostgreSQL 15+ 与 MySQL 8.4 LTS+。这是一套代码写法要求，不强制每个插件都必须部署到两种库。
- 插件在 manifest `databases` 中如实声明支持库；安装到未声明的库时，安装闸必须拦截。
- SandAI 是 1.x 内置 AI 能力，但它不需要也不支持 MySQL，只使用 PostgreSQL 命名连接。宿主主库为 MySQL 时，部署方须另外提供 PostgreSQL 给 SandAI；未提供时 SandAI 显示未启用或不可用，不影响宿主其他功能。
- SandWorkflow 是独立工作流插件，不进框架核心；宿主只提供事件、任务队列与扩展接口。

## 4. 部署前准备

1. 准备数据库：自行创建空数据库和最小权限账号；安装器、迁移执行器和本文都不创建数据库。PostgreSQL 用 15+，MySQL 用 8.4 LTS+。
   PostgreSQL 迁移角色不得依赖超级用户。若部署方加固时收回了 `pg_control_system()` 的 PUBLIC 执行权限，数据库属主或超级用户须授予读取实例标识的窄权限（把 `migration_role` 换成实际角色）：
   ```sql
   GRANT EXECUTE ON FUNCTION pg_control_system() TO migration_role;
   ```
2. 准备 PHP 8.4 与 Composer，安装 `server/` 依赖：
   ```bash
   cd server
   composer install
   ```
3. 准备前端构建环境，仅在需要构建或开发前端时执行：
   ```bash
   cd web
   pnpm install --frozen-lockfile
   pnpm build
   ```
   本地开发按 `vite-frontend-dev` 规则用 `pnpm dev`，不为验证改动做多余构建；生产发布才构建。
4. 复制并填写 `server/.env.example` 为 `server/.env`。示例里的占位口令必须替换；真实 `.env` 不进仓库、不进截图、不进日志。
5. 生产必填并核对：
   - `APP_ENV=production`、`APP_DEBUG=false`；
   - `DB_*` 指向受支持数据库；`DB_CURSOR_HMAC_KEY` 填 base64 编码的 32 字节随机密钥，`DB_REQUIRE_DEPT_VERSION` 先按灰度策略保持 false，旧客户端排干后再切 true；
   - `SAND_SITE_ORIGIN`、CSRF 自定义头、跨域白名单；
   - `SAND_TRUSTED_PROXIES`（只有反向代理/CDN 确实可信才配置）；
   - `SAND_CRYPTO_KEY` 与轮换所需 `SAND_CRYPTO_PREVIOUS_KEYS`；
   - `SAND_IDGEN_ALLOCATION_MODE`、`SAND_IDGEN_DOMAIN_KEY`、`SAND_IDGEN_DEPLOYMENT_KEY`、`SAND_IDGEN_NODE_RANGE`、`SAND_IDGEN_NODE_ID`（lease 必须留空）、`SAND_IDGEN_MAX_CLOCK_BACKWARDS_MS`、`SAND_IDGEN_REGISTRY_URL`、`SAND_IDGEN_WITNESS_URL` 与 witness mTLS 三个文件路径；
   - `SANDADMIN_INSTANCES`（同时接流量的部署副本数，不是 worker 数）。

## 5. 单实例与多实例

- 单实例低端部署可以显式声明 `SANDADMIN_INSTANCES=1`。只有这种部署允许文件存储使用本机磁盘；会话、缓存和限流仍应按生产要求选择共享或数据库驱动，不能靠本机 file 蒙混。
- 多实例部署必须满足：会话共享、缓存/限流共享计数、文件共享存储、定时任务与 outbox 不重复执行、滚动升级先加后删。任一条件不满足就不要按多实例上线。
- 升多实例前先替换本机文件存储并迁移已有文件；否则启动自检应按无状态约束拒绝。

## 6. 启动、健康检查与反向代理

- 后端入口是 `server/start.php`；Windows 开发可按上游 Webman 习惯使用 `windows.php`。启动前先完成 `.env` 和依赖安装。
- 后端默认监听 `0.0.0.0:8791`；可用 `SANDADMIN_SERVER_PORT` 只改端口，或用 `SANDADMIN_SERVER_LISTEN` 覆盖完整监听串。
- 健康检查分存活与就绪：就绪检查应覆盖真实配置的数据库、迁移状态和实际启用的 Redis；不要把“进程还在”当成“可接流量”。
- 反向代理负责 HTTPS 终止时，`SAND_TRUSTED_PROXIES` 只填真实代理 IP/CIDR。未配置时只信直连对端 IP，转发头一律忽略。
- 后台页面与 API 的安全响应头由内核输出；反向代理可以兜底补同一组头，但不得放宽 CSP、HSTS、Origin 与 CSRF 约定。

## 6.1 雪花节点租约启用门禁

- `0008_create_id_node` 必须已由统一迁移执行器完成并记账；启动器不建表、不补登记行。
- 发号登记库必须是 witness 已登记的权威写主，连接使用专用运行角色、`connect_timeout=1..3` 和可验证 TLS；启动后还会查询当前物理会话确实处于 TLS。禁止用 `DB_URL`、从库或代理后的不可识别写主替代。
- witness 的持久化与备份边界必须独立于业务库；运行、登记、恢复三类 mTLS 身份分离。缺独立 witness、缺旧写主隔离证明或缺经证明从未使用的新号段时，fixed 与 lease 都不得启用。生产环境下 `SAND_IDGEN_PRODUCTION_EVIDENCE` 为空即默认停发。
- 生产准入与号段登记使用同一结构化控制证据：`target=sha256:<物理目标摘要>;domain=<发号域>;deployment=<部署键>;range=<起始-结束>;independent_witness=<独立见证审核引用>;old_primary_isolation=<旧写主隔离引用>;clean_range=<清白号段引用>;approval=<签核引用>`。应用只接受不透明引用，证据真值由部署控制端和 witness 审核；格式正确本身不构成生产证明。
- 受控 CLI 的 `register` 先让 witness 验证登记授权并返回一次性授权令牌，再在主库一笔事务写入整段永久行，最后由 witness 开放该号段。witness 拒绝授权时不得落本地永久行；主库提交后 witness 开放失败时保持不可发号，人工按冻结/恢复流程处理。
- 先用受控 CLI 执行 `register --evidence=<structured-control-evidence>` 完成整段登记，再启用发号 worker。计划切主、还原或克隆前执行 `freeze`；恢复只能走 `recover` 并等待 witness 推进新代次后重启 worker。`recover` 证据必须绑定物理目标和发号域，并含 `old_primary_isolation`、`recovery`、`approval`；计划切主时该目标就是替换写主，witness 只在冻结域、隔离证据和一次性恢复授权齐全时把域与节点从旧目标迁移到新目标。修复后先复读全部永久行、归属与 witness 水位，全部一致才开放新代次。
- 释放、崩溃和业务库同身份回档都不允许降低节点上界。发现 `watermark_lost/frozen/primary_unavailable` 时保持停发，不用清理命令绕过。

## 7. 迁移、升级与回退

- 宿主迁移只走 `server/bin/migrate.php` 统一执行器和 `sand_system_schema_migration` 账本；执行入口是 CLI，不开 HTTP。
- 插件迁移随包声明，由同一执行器按插件命名空间和连接记账；插件不得自带私有迁移执行器或第二本账。
- 每份增量迁移必须有同名回退脚本；测试库要验证“升级 → 回退 → 再升级”。
- **生产不执行迁移回退脚本**。生产回退 = 切回上一版签名制品 + 按需恢复备份；回退脚本只允许在经门禁确认的隔离测试库验证，任何在线或生产库都不得执行。
- 迁移前必须拿到恢复点：小库可现场导出，大库登记快照号或 PITR 位点。拿不到恢复点应拒绝迁移。
- 迁移执行器使用独立提交的持久化意图。任何执行失败、结案结果未知或结构不一致都会保留开放意图并阻断后续迁移；只能先 `diagnose`，再凭恢复点和人工核验证据用 `reconcile --resolve=abort|finalize` 结案，禁止自动重放。
- PostgreSQL 业务 SQL、终态结构核验、账本行和意图结案在同一事务；MySQL 逐条登记步骤回执，账本行与意图结案在最后同一个 DML 事务。MySQL `0007` 单位换算属于 DML，缺少完整回执时不能仅凭结构补结案。
- `schema-contract.json` 是随制品分发的审定结构清单，不从目标库学习。候选清单只能由 `server/tests/Integration/Infra/Migration/build-reference-schema-contract.php` 在 APP_ENV=test 的干净参考库重新执行已发布迁移并实际演练 down 后生成；CI 的 PG15/PG17/MySQL8.4 槽位会逐字节复核候选与仓内清单。
- 破坏性变更按 expand/contract 拆版本：先加、回填、换读、后删；“后删”晚一个版本执行。

## 8. 插件安装与升级

- 生产/编译版插件动作只有查看、启用、停用；没有网页安装和升级入口。
- 标准安装/升级路径是离线包 + CLI；未编译开发/构建环境可以有限使用网页申请通道，但该通道只登记请求，网页进程不解包、不执行命令。
- 插件包必须先验签再解包，校验 SHA-256、来源证明、`kernel_api` 区间、`databases`、插件间依赖、SBOM 与前端依赖白名单。
- zip 内不得包含 `vendor/`、`node_modules/`、`install.sql`/`update.sql`/`uninstall.sql`、安装器、更新器、终端脚本或任何“解包即执行”入口。
- 0.x 时代把 `sandadmin-artd/` 目录树拷进 zip、用 `extra.sandadmin.frontend-path` 指向 artd、再由 `sand-publish` 复制前端源码的链路是退役兼容链；1.x 新插件必须使用包内 `web/` 前端源 + 宿主构建期收集。

## 9. 上线前最少核对

- [ ] 数据库版本在支持矩阵内，连接 TLS 与账号权限按最小化配置。
- [ ] `.env` 不含占位口令，未进入仓库、日志或截图。
- [ ] `APP_ENV=production`、`APP_DEBUG=false`，开发登录和开发发信驱动不存在于生产包。
- [ ] 发号器节点段不与另一套部署重叠，登记库、独立 witness、清白号段和恢复演练证据齐全。
- [ ] 反向代理、可信代理、站点源、CSRF、CORS 与 HTTPS 配置一致。
- [ ] 迁移在测试库完成“升级 → 回退 → 再升级”，生产备份/恢复点可用。
- [ ] 插件包验签、digest、SBOM、kernel_api 与数据库声明全部通过。
- [ ] 单实例/多实例拓扑与存储、会话、缓存、限流驱动匹配。
- [ ] 当前 Release 的压测、故障演练、安全审计和发布验收证据已核对；没有证据时不把本文当作生产就绪证明。
