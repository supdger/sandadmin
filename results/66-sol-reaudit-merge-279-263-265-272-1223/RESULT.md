# MCP P0-A 与外围独立 PR (#279/#263/#265/#272) Sol 终审与合入主干结果

- Sol 退出码：0
- Sol 审定顺序：MERGE_ORDER: NONE
- 实际合入主干：无
- 合入失败：无
- 跳过项：无

---

MERGE_ORDER: NONE

## PR #279（`e2211d4`）— 退回返修

单文档预检会拒绝未知属性，未分级字段默认 `internal_only`，显式标记为敏感的指标会被 PHP 预检禁止自由切片。生产注册入口、跨版本字段身份和永禁字段仍未满足 P0 契约红线。本 PR 未接入 MCP 路由或执行 SQL。

1. **P0｜稳定字段 ID 和墓碑缺少跨版本校验。** `server/app/Mcp/Contract/BlueprintValidator.php:392–410,561–671` 只检查当前文档，`ModuleBlueprint.php:59–70` 解析时丢弃墓碑原字段名。以已发布契约为基线校验，保留墓碑的原 ID、原名和删除版本。验收要求字段改名时保留 ID，删除无墓碑、清除历史墓碑、改换或复用已发布 ID 均被拒绝。
2. **P0｜永禁字段仍可被标记为对外可见。** `BlueprintValidator.php:444–458` 允许已识别的凭据字段使用 `masked`，`FieldProtection.php:40–42` 将其判为可对外暴露。以可信分类强制永禁字段使用 `secret_never`，验收覆盖掩码、聚合、原文及指标引用路径。
3. **P0｜生产注册可跳过预检，敏感指标受作者自报值控制。** `ContractRegistry.php:19–38,49–65` 依赖调用方已校验的约定，`BlueprintValidator.php:814–837` 依赖作者填写的敏感标志，`Schemas/module-blueprint.v1.schema.json:178–185` 仅描述切片禁令。生产注册必须统一执行预检，指标分类来自可信字段或指标定义。验收要求未知属性、分类不明或误分级的敏感指标、开启自由切片的敏感指标均无法注册。
4. **P1｜双库预检放行不可移植的定义。** `BlueprintValidator.php:415,499,536–552` 接受最长 128 字符的表名，也未校验主键策略与列类型的组合。同步收紧 PHP 和 Schema，验收覆盖 PostgreSQL 15/17、MySQL 8.4 的标识符边界和无效主键组合。[PostgreSQL 15](https://www.postgresql.org/docs/15/sql-syntax-lexical.html) · [PostgreSQL 17](https://www.postgresql.org/docs/17/sql-syntax-lexical.html) · [MySQL 8.4](https://dev.mysql.com/doc/refman/8.4/en/identifier-length.html)

## PR #263（`9e007b5`）— 退回返修

ZIP 检查已加上条目数、展开体积、路径和软链接限制，并在替换目标文件前检查成品。用主干真实解析器只读检查三份探针清单，三份均被拒绝。

1. **P1｜生成路由未执行声明的用户权限。** `tools/plugin-templates/contract/openapi.yaml.tpl:19–20` 声明了权限，`config/route.generated.php.tpl:12` 直接挂载控制器，`src/Controller/ExampleController.php.tpl:13–30` 无条件返回 `200`。`server/config/middleware.php:32–41` 也没有全局会话鉴权。示例目前返回静态状态和表名。脚手架及探针须接入宿主会话与 RBAC，按真实路由验收匿名 `401`、无权 `403`、有权 `200` 和停用后拒绝。
2. **P1｜发行入口与宿主准入契约不一致。** `tools/plugin-templates/manifest.json.tpl:6–9,20–23` 无 `kernel_api_max` 且固定包含迁移声明。主干 `server/plugin/sandadmin/src/Module/Package/PluginPackageManifest.php:59–71,88–103` 要求上限并采用不同的依赖范围格式，`PackageArchive.php:80–87,124–129` 拒绝迁移载荷。若该批产物属于 N00 过渡夹具，须限制在夹具入口并清楚标明。作为发行包交付时，须用同一宿主的真实安装预检验收成品，并覆盖依赖满足和缺失两条路径。
3. **P1｜双库迁移清单无法通过执行器。** `tools/plugin-templates/database/migrations/{pgsql,mysql}/schema-contract.json.tpl:5–9` 将受管对象、版本结构和文件摘要留空，`server/plugin/sandadmin/src/Infra/Migration/MigrationSchema.php:101–142` 会拒绝。补齐两方言经参考库审定的清单，在 PostgreSQL 15/17、MySQL 8.4 隔离环境用真实执行器完成升级、回退、再升级。

## PR #265（`4f3e655`）— 退回返修

正式目录为空，数据库元数据底线为 PostgreSQL 15、MySQL 8.4，现有目录断言 18 项通过。本 PR 的阻断点在冻结的上架契约，没有宿主运行代码或 SQL 变更。见 `catalog.json:12–44`。

1. **P1｜可信发布源可由待校验目录自行声明。** `docs/plugin-catalog.md:106–109` 将首期来源限定为 GitHub Release，但 `docs/contracts/catalog.schema.json:62–95` 允许任意主机与 HTTPS 模板，`tests/catalog/lib/CatalogValidator.php:310–335` 又用目录原文建立信任列表。固定首期 GitHub Release 的规范主机、端口和路径模板，ZIP、分离签名与 SBOM 共用校验。验收须拒绝目录自报的新来源及非规范端点。
2. **P1｜目录可接受宿主无法解析的插件组合。** `tests/catalog/lib/CatalogValidator.php:82–112,219–232` 缺少 N00 规范化命名冲突检查，依赖校验也只看自身和目标条目是否存在。对齐 `docs/plugin-catalog.md:68–72,140–141,192`，验收须拒绝保留别名、规范化重名、表前缀包含冲突、无匹配依赖版本和多插件环，同时接受合法依赖链。

## PR #272（`b3167ec`）— 退回返修

Shell 语法和两份 Compose 配置渲染通过。部署路径仍有以下 P1 阻断。

1. **P1｜PostgreSQL 业务进程持有集群超级用户凭据。** `deploy/docker/docker-compose.pg.yml:15–20,69–74,105–111` 将 `POSTGRES_USER` 及口令同时用于初始化、安装和业务运行。分离初始化和业务角色，验收 PostgreSQL 15/17 的首装与迁移通过，常驻角色 `rolsuper=false` 且权限限于应用所需范围。[PostgreSQL 官方镜像说明](https://hub.docker.com/_/postgres#postgres_user)
2. **P1｜默认部署可直连明文管理入口。** 两份 `deploy/docker/docker-compose.*.yml:96–97` 将 HTTP `8080` 发布到所有接口，`deploy/nginx/docker.conf:29–46` 继续转发 API。宝塔安装的 SSH 隧道也不会改变 `server/config/process.php:27–28` 的全接口监听。默认绑定回环，远程负载均衡入口限制到受控来源。验收 HTTPS 登录可用，非受控客户端无法直连 `8080` 或 `8791`。[Docker 端口发布说明](https://docs.docker.com/engine/network/port-publishing/)
3. **P1｜裸机生产安装和升级会启动开发构建。** `docs/install/bt-panel.md:57–78`、`docs/install/upgrade-rollback.md:25–46` 直接从源码构建并启动。`server/support/bootstrap.php:56–60` 读取跟踪的开发标记，`server/plugin/sandadmin/config/route.php:33–50` 据此注册开发路由。让两条生产路径使用已剔除开发代码的制品，验收产物及实际路由表均无开发登录、开发 MCP 和演示路由。
4. **P1｜升级可以在数据库就绪前放行新版。** `docs/install/upgrade-rollback.md:13–23` 先启动再说明迁移，`deploy/docker/install-entrypoint.sh:9–12` 遇现有安装锁直接成功，两份 Compose `:45–53` 只用端口判断后端健康。将受控迁移和 `/health/ready` 放到新版接流量之前，验收三种数据库版本上的存量升级、迁移失败阻断及安全重试。

**核验范围**　四个候选共享基线 `f362146`，六组只读合并预览均无文本或文件目录冲突，四个 diff 的 `git diff --check` 均通过。GitHub CI 状态因 API 不可达未复核，且本轮未实跑容器镜像、双库迁移、生产部署或线上验收。仓库保持干净，未提交或合入。

**模型记录**　主 Agent 实际为 `gpt-6.2-sol / high / openai`。`mcp_contract`、`plugin_probe`、`market_contract`、`production_package` 的派发请求均继承父配置，关联线程的实际记录均为 `gpt-6.2-sol / high / openai`。
=== RUN COMPLETE ===
