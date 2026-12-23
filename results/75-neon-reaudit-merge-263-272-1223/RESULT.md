# PR #263/#272 Gemini 4 Neon 终审与合入主干结果

- 实际合入主干：#272
- 退回返修：无
- 合入失败：#263(merge_failed)
- 跳过项：无

---

## PR #263

VERDICT: APPROVE

### 审查结论（PR #263：`feat(plugin): S08 N00 插件脚手架与探针插件`）

上一轮 Sol 终审打回的 3 项阻断项已全部闭环，未发现新引入的 P0/P1 安全、权限或破坏性缺陷，9 项必需 CI 门禁（`dependency-audit`、`pre-merge --fast`、`test-integrity`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`）全部通过。

1. **生成路由接入宿主会话、RBAC 与插件启用态门禁：已闭环**
   - 模板路由 `tools/plugin-templates/config/route.generated.php.tpl` 已改为通过 `PluginHttpEntry::callback(...)` 登记，模板控制器 `ExampleController::index` 接收宿主签发的 `PluginConnectionIdentity` 与 `ConnectionRegistry`，不再直挂匿名控制器。
   - `ContractBuild.php` / `PhpEmit.php` / `PluginExecutionCatalog.php` 已将 `permission_kind` 与 `permission_codes` 纳入静态路由绑定与强校验；`tools/check-route-permission.php` 已补充插件契约与 `plugin-routes.generated.json` 权限门槛对账。
   - `BizKernel::dispatchPluginHttp` 与 `assertPluginHttpPermission` 已在分发前执行认证、RBAC 鉴权与 `PluginRegistry::installedVersion` 状态门禁，并由 `ConnectionRegistryTest` 实测覆盖匿名 401（`UNAUTHENTICATED`）、无权 403（`PERMISSION_DENIED`）、有权 200（`OK`）、停用/未安装 403（`PLUGIN_DISABLED`）。

2. **模板 manifest 补齐 `kernel_api_max` 并对齐真实准入解析：已闭环**
   - `tools/plugin-templates/manifest.json.tpl` 及 4 个探针夹具已补齐 `kernel_api_max`（`1.9.9`）、双库 `database_requirements`、`uninstall.data_policy=retain` 且发行清单不携带 `migrations`（N00 过渡期打包自动剔除 `database/migrations/`）。
   - `PackageExecutorTest::testProbePackagesPassRealAdmissionAndDependencyGate` 已通过主干真实 `PluginPackageManifest::parse`、`PackageArchive::inspect` 与 `PackageExecutor::install` 依赖门禁验证。

3. **双库（PG/MySQL）迁移清单与真实升级/回退/再升级闭环：已闭环**
   - 模板与探针夹具均已按 `pgsql`/`mysql` 分目录生成 `0001_create_record.sql`、`0001_create_record.down.sql` 与 `schema-contract.json`（经 `tools/sand-plugin-migration-contract.php` 调用真实 `MigrationSchema::stepsForSql` 与 `MigrationCatalog::load` 即时校验）。
   - `MigrationRunner::downgrade` 已支持以 `0000` 作为初始迁移回退边界；`ProbeMigrationSchemaTest` 与 `ProbeMigrationRunnerTest` 已在 PG15/PG17 与 MySQL 8.4 真库集成 CI 中完整跑通 `upgrade -> downgrade('0000') -> upgrade` 闭环。

4. **合入前提示（非代码缺陷）**
   - PR 元数据显示当前 `mergeable: CONFLICTING`（且 `Devin Review` 因此跳过）；放行后合入前需先基于最新 `main` 解决分支冲突并确认冲突解决后的 CI 保持全绿。

---

## PR #272

VERDICT: APPROVE

### 终审结论（PR #272：`feat: 补齐 1.x 开箱安装与生产部署交付包`）

上一轮 Sol 终审打回的全部阻断项均已完整闭环，未发现新引入的 P0/P1 安全、权限或破坏性缺陷，且全部 CI 门禁（`dependency-audit`、`pre-merge --fast`、`test-integrity`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`、`Devin Review`）均为绿灯，同意放行合并。

#### 重点阻断项复核结果

1. **PostgreSQL 初始化超级账号与常驻业务账号分离（`rolsuper=false`）—— 已闭环**
   - `deploy/docker/docker-compose.pg.yml` 将初始化超级账号分离为 `sandadmin_admin`（`POSTGRES_PASSWORD`），`installer` 与 `server` 仅使用无特权业务账号 `sandadmin`（`POSTGRES_APP_PASSWORD`），不向业务容器注入超级账号口令。
   - `deploy/docker/bootstrap-pg-role.sh` 对新装与旧版“业务名即引导超级用户（oid 10）”数据卷均完成降权收口，转移旧业务对象所有权并禁用旧引导角色登录，强制校验 `rolsuper|rolcreatedb|rolcreaterole|rolreplication|rolbypassrls = false|false|false|false|false` 及迁移 DDL 实测；配套 `tests/Deploy/postgres-role-bootstrap-test.sh` 覆盖 PG 15/17 新装、旧卷升级与幂等重试。

2. **默认回环绑定，禁止 `0.0.0.0` 明文暴露 8080/8791 —— 已闭环**
   - `server/config/process.php` 默认监听已由 `http://0.0.0.0:` 收口为 `http://127.0.0.1:`。
   - `deploy/docker/docker-compose.pg.yml` 与 `deploy/docker/docker-compose.mysql.yml` 中 `server` 固定监听 `http://127.0.0.1:8791`，`web` 通过 `network_mode: service:server` 走回环转发且不独立发布端口，宿主机唯一 HTTP 入口绑定 `127.0.0.1:8080:8080`，数据库与 Redis 均不暴露宿主机端口；Nginx 通用/宝塔模板 80 端口仅放行 ACME 并全量 `301` 跳转 HTTPS。

3. **裸机生产安装与升级仅消费正式生产制品，不启动开发构建 —— 已闭环**
   - `deploy/release-artifact.sh` 与 `docs/install/bt-panel.md`、`docs/install/upgrade-rollback.md` 统一收口为消费 `sandadmin-<版本>.tar.gz` 发行制品（`releases/` + 原子切换 `current` + `shared/runtime`），不在生产机执行源码构建或依赖安装。
   - `tools/check-production-routes.php` 在 `tools/build-release.sh` 与 `deploy/release-artifact.sh` 两侧共同执行 fail-closed 校验：要求 `build_kind === 'compiled'`、禁止开发专用文件残留，并真实加载 Webman 路由表校验 `dev-login`、`/api/admin/mcp`、`/api/dev/stream`、`DemoNote` 等零注册；`Dockerfile.server` / `Dockerfile.web` 同样复用 `tools/strip-dev.php` 剔除开发代码。

4. **升级先执行受控迁移与 `/health/ready`，迁移失败阻断新版接流量 —— 已闭环**
   - 裸机/宝塔升级（`deploy/release-artifact.sh`）强制校验 `--recovery-point`，严格按“校验制品 → 停止当前服务 → 切换 `current` → `migrate.php up --recovery-point=...` → 启动服务 → 轮询 `deploy/health-ready.php`（HTTP 200 且 `status=ready`）”执行；停止失败、迁移失败或 `/health/ready` 未就绪均原样阻断并保持服务停止，防止新版接流量。
   - Docker 存量升级（`deploy/docker/install-entrypoint.sh`）先执行 `migrate.php status`，有待执行迁移时强制要求真实 `SAND_UPGRADE_RECOVERY_POINT`（不虚构恢复点），`migrate.php up` 失败则非零退出，`server`（依赖 `installer: service_completed_successfully`）与 `web`（依赖 `server: service_healthy`）均不启动。
   - `server/plugin/sandadmin/bin/migrate.php` 与 `MigrationCommand.php` 补齐了 `.env` 不可变加载与结构化 `DB_TLS_*` 参数透传，并配有 `MigrationCommandSecurityTest`、`tests/Deploy/release-artifact-test.sh`、`tests/Deploy/docker-install-entrypoint-test.sh`、`tests/Deploy/health-ready-test.sh` 验证。

#### 非阻断改进建议（P2，不阻塞合并）
- `deploy/docker/install-entrypoint.sh` 在 `installer` 容器中以 `user: root` + `umask 077` 执行 `php webman sand:install`（挂载共享卷 `server-runtime:/var/www/html/runtime`），而常驻 `server` 容器以 `www-data` 运行。建议后续迭代将 `umask 077` 仅限定在写入 `.env` 的子 shell 内，或在安装/迁移完成后对 `/var/www/html/runtime` 显式收口属主为 `www-data:www-data`，避免未来 `runtime/` 下产生由 `installer` 创建且需 `www-data` 读写的文件时出现权限摩擦。

---

## Merge Log
```
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/263	Skipped: resolve merge conflicts to get a review
dependency-audit	pass	1m11s	https://github.com/supdger/sandadmin/actions/runs/51326716153/job/158563373170	
mysql-integration-mysql8.4	pass	4m56s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374435	
phpstan	pass	32s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374467	
phpunit	pass	24s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374532	
postgres-integration-pg15	pass	2m48s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374365	
postgres-integration-pg17	pass	2m36s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563375136	
security-regression	pass	19s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374514	
test-integrity	pass	13s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374053	
快档：pre-merge --fast（本地同一套门禁）	pass	4m44s	https://github.com/supdger/sandadmin/actions/runs/51326716180/job/158563374380	
X Pull request supdger/sandadmin#263 is not mergeable: the merge commit cannot be cleanly created.
To have the pull request merged after all the requirements have been met, add the `--auto` flag.
Devin Review	pass	0	https://app.devin.ai/review/supdger/sandadmin/pull/272	2 findings for you to triage
dependency-audit	pass	1m2s	https://github.com/supdger/sandadmin/actions/runs/51336366063/job/158596207766	
dependency-audit	pass	58s	https://github.com/supdger/sandadmin/actions/runs/51336378912/job/158596250928	
mysql-integration-mysql8.4	pass	4m27s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208192	
mysql-integration-mysql8.4	pass	4m41s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254622	
phpstan	pass	28s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208126	
phpstan	pass	29s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254978	
phpunit	pass	26s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208223	
phpunit	pass	25s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596253975	
postgres-integration-pg15	pass	2m47s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208094	
postgres-integration-pg15	pass	2m44s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254582	
postgres-integration-pg17	pass	2m49s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596207496	
postgres-integration-pg17	pass	2m54s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254957	
security-regression	pass	17s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208016	
security-regression	pass	14s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254726	
test-integrity	pass	19s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596207908	
test-integrity	pass	17s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254696	
快档：pre-merge --fast（本地同一套门禁）	pass	4m45s	https://github.com/supdger/sandadmin/actions/runs/51336365933/job/158596208053	
快档：pre-merge --fast（本地同一套门禁）	pass	3m22s	https://github.com/supdger/sandadmin/actions/runs/51336378904/job/158596254940	
```

=== RUN COMPLETE ===
