# SandAdmin 1.x 接口约定（api-conventions）

本文件是 `contract/openapi.yaml` 的人读配套文档：写清跨所有接口的通用约定。
机器可读的部分（错误码总表、权限树、MCP 工具表）以 openapi.yaml 的 `x-` 段为
唯一权威，本文只解释用法与纪律，不重复登记。

## 1. 适用范围与版本前缀

- 管理端接口统一挂在 `/api/admin/v1` 前缀下；插件接口统一挂
  `/api/admin/v1/plugin/<app>/`（`plugin/` 段做命名空间隔离）。
- 路由表、权限注册表、MCP 工具表、错误码注册表、错误码中文语言包、
  前端 TS 类型、测试骨架七样产物全部由 `tools/contract-build` 从契约机械生成；手改产物会在
  `tools/contract-build --check` 一致性门禁被打回。
- 三组路由清单口径（openapi.yaml `x-permission` 取值决定归属）：
  - **公开清单**（`public`）：不鉴权。当前 100 条常驻路由里没有公开端点。
  - **登录即可**（`authenticated`）：只要求有效身份，无具体权限码。
  - **持码清单**（单码或 `any_of`/`all_of` 对象形态）：要求对应权限码；
    `super` 为超管判定（PackageOps::guard 一族）。
  - 「本人或持码可看全部」这类属主规则：路由层只声明 `authenticated` 或
    `any_of`，属主兜底是代码逻辑，在 operation `description` 里写明。

## 2. 响应信封

### 2.1 成功信封

```json
{"code": "OK", "message": "操作成功", "data": {}, "request_id": "req_xxx"}
```

- HTTP 恒为 200；`code` 固定字符串 `OK`；`data` 为业务负载（对象、数组、
  标量或 null，空结果用 `{}`）。
- 成功判定只看 `code === 'OK'`；前端 `admin-web/src/lib/adminClient.ts` 已按此收口。

### 2.2 失败信封

```json
{"code": "ROLE_NAME_TAKEN", "message": "这个角色名称已经有人用了", "fields": {"name": ["这个角色名称已经有人用了"]}, "request_id": "req_xxx"}
```

- HTTP 用真实状态码（4xx/5xx）；`code` 是 `x-error-catalog` 登记的稳定码，
  只用于分支判断，不直接展示；`message` 是大白话可展示文案。
- `fields` 是 `{字段名: [文案]}` 的字段级错误，空集输出 `{}`。
- `request_id` 与响应头 `X-Request-Id` 一致，链路追查用。

### 2.3 二进制下载端点

`/files/{file_id}/download`、`/tasks/{task_id}/download` 成功时返回文件流；
失败仍按 2.2 返回 JSON 信封（`Content-Type: application/json` 区分）。

CSV/表格文本下载额外遵守统一单元格编码规约，不在各业务里另写私有转义：
单元格始终用双引号包住，双引号写成两个双引号；若去掉开头空白和控制字符
后的第一个字符是半角或全角 `=`、`+`、`-`、`@`，或是 Unicode 减号 `−`，
在原文最前面补一个英文单引号作为文本标记。规则不裁剪、不改写单元格原文
中的逗号、换行或其他内容，避免导出时被电子表格当公式执行。

### 2.4 错误码总表

权威清单是 openapi.yaml 顶层 `x-error-catalog`（`码 → {http_status, summary}`），
生成 `ErrorCodeRegistry::HTTP_STATUS`/`ALL` 常量表、`MESSAGE_KEYS` 映射和
`server/plugin/sandadmin/resource/translations/zh_CN/error.php` 默认文案包。`summary` 就是
该错误码的用户可见默认文案；错误码 `FOO_BAR` 的语言包 key 是小写蛇形
`foo_bar`。1.0 只出中文包；新增语言时只增加对应 locale 的 `error.php` /
`error_detail.php` 并调整 translation 配置，不改错误装配代码。字段级与
场景文案放在手维护的 `zh_CN/error_detail.php`，代码经
`ErrorText::detail('<小写蛇形 key>')` 取用。`php tools/check-error-i18n.php`
校验错误码覆盖、detail key 登记和接口错误面新增硬编码中文；存量硬编码用
`tools/error-i18n-baseline.json` 记数，只许收缩不许扩大。

- 条目可加 `const: <大写蛇形常量名>` 给 PHP 常量另取短名：线上码值不变，
  只有常量名变化（用于码名超 4 词上限的既有码，如
  `MCP_HIGH_RISK_NOT_OPEN` → `ErrorCodeRegistry::MCP_HIGH_RISK_CLOSED`）；
  不写 `const` 时常量名即码名。两个码声明同一 `const` 构建失败。

- 五个通用码 `VALIDATION_FAILED`/`UNAUTHENTICATED`/`PERMISSION_DENIED`/
  `CSRF_REJECTED`/`INTERNAL_ERROR` 标 `common: true`，接口不用逐个在
  `x-error-codes` 声明。`CSRF_REJECTED` 由全局 CsrfMiddleware 对
  `/api/admin/v1` 写操作发出。
- 业务码必须在 `x-error-catalog` 先登记再在接口 `x-error-codes` 引用；
  未登记引用直接构建失败（「码先登记再使用」是门禁不是纪律）。
- `VALIDATION_FAILED` 在装配层有 400/422 两种状态取值，语义相同。

## 3. 请求通用约定

- **分页**：默认列表接口查询参数 `page`（≥1，默认 1）与 `page_size`（1–100，
  默认 20）；响应 `data` 为 `{items, total, page, page_size}`。增长表新列表可声明
  `pagination=cursor`：请求用 `limit`（1–100，默认 20）与上一页 `next_cursor`，
  响应 `data` 为 `{items, next_cursor, has_more}`，末页 `next_cursor=null`；
  不得混带 `page/page_size/sort`，游标伪造、过期或跨范围复用返回 422。
- **幂等**：非 GET 写操作支持 `Idempotency-Key` 请求头
  （`^[A-Za-z0-9._~-]{1,128}$`）；同键同请求的留存窗口至少 72 小时，
  当前默认 96 小时；窗口内重放首次结果，同键不同体返回 409
  `IDEMPOTENCY_KEY_REUSED`。
  客户端响应丢失或结果拿不准时，不得换键或改参数盲目重试；应使用原
  `Idempotency-Key` 与原请求体重放，或查询既有结果。审批单按单号查回执
  属于审批状态机后续专项，本单不承诺。
- **请求标识**：`X-Request-Id` 头可传入（合法字符集
  `^[A-Za-z0-9._~-]{1,128}$`），否则服务端生成 `req_` 前缀随机值。
- **并发控制**：编辑类写接口用 `version` 字段乐观锁，冲突返回 409
  `STALE_VERSION`。部门的业务版本是十进制字符串；删除用 `If-Match: "<version>"`，
  格式错误或严格模式缺版本返回 422。
- **参数命名**：路径/查询/JSON 字段一律小写蛇形，与数据列同名。
- **查询参数登记口径（现状）**：`tools/contract-build` 会把 operation
  `parameters` 解析进契约结构，但后续生成器目前不把 query 参数生成进
  TypeScript 或 PHP 类型；因此新增 query 参数时不能只改 openapi 后就算完成。
  必须在 operation `description` 写明参数名、类型、默认值/取值约束，在后端
  装配层做显式校验，在前端 `AdminQuery` 类型与 mock/测试里同步落地。若后续
  把 query 参数纳入机械契约，须一次性说明并重发全部生成物（含
  `server/config/` 下机械产物），不能只提交部分生成文件。

## 4. 权限码与扩展字段

- 权限码形如 `<域>:<资源>:<动作>`；宿主域为 `system`，插件域为
  `sand_<插件词干>`；`mcp:dev:*` 是 MCP 凭据 scope 命名空间，不进权限树。
- operation 级扩展字段：`x-permission`（必写）、`x-mcp`（可选）、
  `x-error-codes`（可选，业务码）、`x-handler`（路由表处理器，宿主内部用）。
- 顶层扩展段：`x-error-catalog`（错误码总表）、`x-permissions`（不挂接口
  的码）、`x-permission-tree`（角色配置展示树）、`x-sidebar-menus`
  （侧栏菜单键）、`x-admin-permissions`（管理员高危码清单）、
  `x-mcp-tools`（不绑接口的独立工具，只许 `dev_only: true`）、
  `x-connections`（插件命名连接声明，宿主契约不出现）。

## 5. MCP 工具三档

`x-mcp.tier` 与 `x-mcp-tools[].tier` 只许 `read`/`write`/`high_risk`：

- `read`：只读直执。
- `write`：普通写，必带 `idempotency_key`，支持 `dry_run`（只回显不执行）。
- `high_risk`：高危写，不执行，只生成待确认请求（待确认链路未开放前按
  `MCP_HIGH_RISK_NOT_OPEN` 返回）。

`input` 里不写 `idempotency_key`/`dry_run`：生成器按档位自动注入
（write/high_risk 注入 `idempotency_key` 必填 + `dry_run` 可选），
手写与注入形状不一致直接构建失败。`public`/`authenticated` 接口挂
write/high_risk 档同样构建失败（写工具必须有明确权限码）。

## 6. 插件命名连接（x-connections）

插件使用独立命名连接（独立库，如 SandAI 的 `sandai`）时在片段顶层声明
`x-connections` 列表，每条连接五个必填键加两个条件必填键：

```yaml
x-connections:
  - name: sandai                    # 小写蛇形，片段内唯一；default/pgsql/mysql 保留
    connections_per_process: 2      # 每进程占用连接数（主从各 1 = 2），正整数
    ledger: per_connection          # 固定值：迁移账本记在本连接的库、迁移锁按连接加
    outbox: business_database       # 或 none；outbox 表随业务所在连接
    outbox_relay: per_connection    # outbox 为 business_database 时必填固定值
    audit_sink: kernel_async        # 或 none；审计经事件/队列异步落内核审计面
    audit_records: local            # audit_sink 为 kernel_async 时必填固定值
```

- `outbox`/`audit_sink` 取 `none` 表示该连接不用 outbox/审计，此时对应的
  `outbox_relay`/`audit_records` 不许出现；取了 `none` 又声明伴随键按
  构建失败处理，「未声明」与「声明不用」由此可分。
- `connections_per_process` 汇总进构建产物
  `server/plugin/sandadmin/config/connection-budget.generated.json`
  （`plugin_per_process`），容量评审按公式「进程数 ×（宿主连接数 +
  命名连接数）」重算连接账；装带命名连接的插件必须先看这份产物漂移。

## 7. dev 面边界

开发构建私有的 5 条免登录路由与 4 个 `dev_*` MCP 工具属开发链：
路由在 `server/config/route.php` 的哨兵段手写、不进本契约 paths，
打包时由开发构建剔除；dev 工具走顶层 `x-mcp-tools` 且必须
`dev_only: true`。生产制品整条链不存在。

---

## 8. N00 全局契约冻结：现有能力与目标能力区分

本节至第 15 节对应施工包 N00 冻结的 1.x 插件全生命周期与核心剥离全局契约
（依据 D01–D05 拍板）。

- **现有运行态**：`contract/openapi.yaml` 的 `paths` 段已切换为纯核心宿主路由，
  不再保留内置 SandAI 管理或对话端点；历史 AI 数据、权限映射与接管路径仍由
  `x-migration-bridge-contract` 冻结，独立 sand-ai 插件声明自己的契约片段。
- **已落地**：`GET /api/admin/v1/plugins/runtime` 已迁入 `paths`，返回值见第 10 节。
- **目标冻结态**：新增端点（`/api/admin/v1/plugins/{plugin_code}/enable`、
  `/{plugin_code}/disable`、`/api/admin/v1/security/sudo/challenges`、`verify`）
  已在 `contract/openapi.yaml` 的 `x-target-paths`、`x-plugin-lifecycle`、
  `x-plugin-manifest-contract`、`x-plugin-naming-rules`、`x-assembly-contract`、
  `x-migration-bridge-contract` 与 `components.schemas` 冻结；对应错误码已进入
  `x-error-catalog`。`N08/N09` 落地控制器方法后，由 `N11` 正式将 `x-target-paths`
  迁入 `paths`。

## 9. 插件全生命周期状态机、锁顺序与错误码

### 9.1 持久状态、派生运行态与申请状态

- **插件持久状态（7 态，替代旧 `installed`）**：`installing`、`disabled`、`enabled`、
  `upgrading`、`uninstalling`、`uninstalled`、`broken`。历史账本中的 `installed`
  在 N01 迁移后映射为 `enabled`，新代码禁止再写入 `installed`。
  旧版没有插件级停用动作，也不存在明确且无歧义的旧版插件停用记录：旧 `installed` 一律
  映射为 `enabled`，`uninstalled` 保持不变。隐藏菜单与定时任务开关在旧版是两项独立配置，
  插件仍可能继续执行，不作整插件停用证据。
- **启停归属**：首装与卸载后重装在受控安装闭环完成后落账本为 `disabled`，
  经独立启用入口校验后才转入 `enabled`；升级、升级失败和卸载失败的恢复保留动作前的状态、
  期望状态和执行资格。旧账本迁移的 `installed → enabled` 不作为新安装的启用规则。
- **派生运行状态（仅诊断展示，不得覆盖持久状态）**：`ready`、`draining`、`blocked`、
  `files_missing`、`assembly_mismatch`、`recovery_required`。
- **生命周期申请状态**：`queued`、`running`、`succeeded`、`failed`、`recovering`、
  `cancelled`。
- **生命周期动作**：`install`、`upgrade`、`enable`、`disable`、`uninstall`、`recover`、
  `purge_offline`（仅离线维护，1.0 不对网页开放）。

### 9.2 唯一执行器与严格锁顺序（L0–L4）

网页通道与 CLI 通道共用统一生命周期申请表（`sand_system_lifecycle_request`）与唯一
执行器（`PackageExecutor`），严禁绕过申请单直接修改文件或数据库结构：

1. **L0 幂等请求**：`request_id` 唯一约束 + `request_hash`（同键同体返回原申请，
   同键异体返回 `409 IDEMPOTENCY_KEY_REUSED`）。
2. **L1 全局单飞**：复用现有唯一索引 `uk_sand_system_lifecycle_request_single_flight`
   （覆盖 `queued`/`running`），单飞竞争不排队，直接返回 `409 PLUGIN_BUSY`。
3. **L2 生命周期执行租约**：`DatabaseLeaseLock`（资源键 `host.plugin.lifecycle`，
   默认 TTL 30 秒、续租 5 秒，递增 `fence_token`）。租约失效后旧执行器即使完成已提交
   DDL 也不得继续激活制品或写成功状态，返回 `409 LIFECYCLE_LEASE_LOST`。
4. **L3 目标库迁移锁**：固定物理连接 `MigrationLock`；连接丢失即中止并保留开放意图，
   禁止自动重连继续下一条 SQL。
5. **L4 装配发布切换**：单一发布者校验 `expected_previous_release_id` 后同文件系统原子
   切换激活指针。

### 9.3 强制不变量

- `GET /api/admin/v1/lifecycle-requests/{request_id}` 必须纯只读，严禁调用 `advance()`
  或产生任何写副作用。
- 首装与重装成功后保持 `disabled`。正式离线入口为 `php tools/package-ops enable <app>`，
  沿用安装时的账本与路径选项；启用前校验本代文件的插件标识、版本与清单摘要、兼容性、
  已启用依赖及生成契约，然后调用 `recordEnable()`。启用失败不提前放行，修复原因后可重试。
  网页元数据登记不替代实际包安装与文件校验；HTTP 启用入口仍按 N09/N11 的目标端点计划接入。
- 1.0 退役演示性质的在线系统升级写入口（`/api/admin/v1/system/update/start` 等），仅
  保留真实版本信息与离线发布指引。

## 10. 插件运行清单与 0 延迟停用失效契约

- 后端提供 `GET /api/admin/v1/plugins/runtime`（必须注册在 `/plugins/{plugin_code}` 之前，
  避免动态路径冲突），返回 `PluginRuntimeManifest`（含 `assembly_release_id`、
  `assembly_sha256`、`state_version`、`authz_version` 与各启用插件的路由前缀、菜单键、
  扩展槽位与懒加载前端入口）。
- **0 延迟停用底线**：停用事务提交后，任何新进入的插件 HTTP 读写请求、定时任务认领、
  新建 SSE 连接必须立即返回 `403 PLUGIN_DISABLED` 或拒绝认领，**严禁依赖 5 秒 TTL 缓存
  放行**。已运行的 SSE 连接在 ≤5 秒内完成周期授权复核并受控关闭。
- 后端必须显式区分 `installedVersion()`、`enabledVersion()` 与 `isExecutable()`，避免
  把停用插件误判为已卸载。
- 前端按 `state_version`/`authz_version` 驱动刷新运行清单，配最长 5 秒兜底隐藏菜单；
  角色保存权限时必须保留未展示的停用插件历史授权。

## 11. 网页通道二次验证（sudo）与卸载数据保留（D03）

### 11.1 网页写通道关闭

1.0 的安装、升级、批量升级、上传、卸载和系统升级只能由负责部署的人在服务器上用命令行执行。
对应网页接口在任何构建形态与环境变量下都固定返回 `403`（插件为 `PLUGIN_OPERATION_FORBIDDEN`，
系统升级为 `SYSTEM_UPDATE_OPERATION_FORBIDDEN`），不读写申请表；概览与升级状态里的
`package_ops_enabled` 恒为 `false`。未登录仍先返回 `401`。

命令行操作在改动文件、账本和数据库之前拒绝下面几种不支持的情况：

- 宿主启用了签名装配，或已装插件仍用旧式 `config/route.php` 且没有 `contract/openapi.yaml`
  时要求升级：返回 `ASSEMBLY_MISMATCH`。后者请保留数据卸载后再安装新版本。
- 包里带数据库迁移（清单声明了非空 `migrations`，或任何位置有 `migrations` 目录）：检查、安装、
  升级和认领排队申请都返回 `PLUGIN_MIGRATIONS_FORBIDDEN`。1.0 没有给插件登记受限的独立数据库账号，
  不会用宿主账号执行插件 SQL。
- 宿主已把存量编号切换到 `leased`：安装、升级、启用、停用和卸载都返回 `PLUGIN_OPERATION_FORBIDDEN`，
  因为命令行没有发号许可，写不了申请单。处理办法见
  `server/plugin/sandadmin/docs/legacy-id-cutover.md`。

已经装过的带迁移插件可以停用和卸载，卸载只移走插件文件，业务表、数据、迁移账本与对象登记都保留；
但不能再用带迁移的包升级或重装。恢复命令只读迁移账本，不执行也不补记任何迁移：账本里有未结案的
迁移或结果不明时保留现场并返回 `PLUGIN_RECOVERY_REQUIRED`，由人工核查。

插件安装、升级或卸载换代后，尚未重启的宿主进程不再受理该插件的请求，默认路由返回
`403 PLUGIN_DISABLED`，契约路由返回 `409 ASSEMBLY_MISMATCH`；其他插件不受影响，重启宿主后恢复。

### 11.2 重新开放的前提

下面的冻结契约尚未实现，也不注册路由。重新开放网页写通道前，必须同时具备已装配的消费者、
受信任管理网络校验和操作级一次性二次验证：

- 流程：`POST /api/admin/v1/security/sudo/challenges` 发起挑战 →
  `POST /api/admin/v1/security/sudo/verify` 校验口令或 TOTP → 签发 `SudoApprovalToken`
  （默认有效期 300 秒、单次消费）。
- 凭据强制绑定 `user_id`、`session_id`、`authz_version`、`operation`、`plugin_code`、
  `target_version`、`package_sha256`、`request_hash`、`expires_at`、`consumed_at`。
  任一字段不匹配返回 `422 SUDO_CHALLENGE_INVALID`，重复消费返回 `409 SUDO_CHALLENGE_CONSUMED`。
- CLI 通道进入同一申请表，使用真实 `actor_type=cli` 与可审计 `actor_ref`，严禁冒用虚构
  超管用户 ID。

### 11.3 卸载与数据清理边界（D03）

- 普通卸载永远保留业务数据与迁移历史快照。
- 网页卸载接口整体关闭，提交 `purge_data=true` 同样被拒绝。
- 1.0 不开放网页删表清理，也不随生产宿主提供删表工具；独立清理仅限离线维护流程，且
  必须逐对象核验所有权登记表 `sand_system_plugin_object`、恢复点与独立审批凭据；该流程
  目前没有实现，执行器一律拒绝。

## 12. 插件 `manifest.json`、发行包布局与所有权契约（D02）

- **标准发行 ZIP 布局**：根层包含 `manifest.json`、`composer.lock`、`sbom.cdx.json`、
  `LICENSE`，业务载荷统一位于 `plugin/<app>/`（含 `src/`、`contract/openapi.yaml`、
  可选 `config/`、`database/migrations/`、`resource/`、`plugin-web/<app>/`）；分离
  签名与 SHA-256 摘要置于包外，禁止空锁文件或空 SBOM 占位。
- **命名空间**：沿用 `plugin\<stem_compact>\src\`（如 `sand-ai` 为 `plugin\sandai\src\`），
  `source_dir` 固定 `src`，前端源码固定 `plugin-web/<app>/`。
- **数据库与迁移声明**：沿用非空 `databases`（`pgsql`/`mysql` 子集），新增结构化
  `database_requirements`（声明每驱动 `min_version` 及 `extensions.required`/`optional`），
  以及 `migrations`（`namespace` + 按方言声明 `directories`，每目录必带 `schema-contract.json`）。
  `migrations` 是预留格式：验包照常核对 SQL 与结构清单，但 1.0 拒绝安装和升级带它的发行包，见 11.1。
- **迁移目标连接**：以后放开迁移时，先只支持未声明 `x-connections` 的插件携带 `migrations`
  （落宿主连接）；片段声明独立命名连接且清单携带迁移的仍须拒绝。连接映射契约补齐前，严禁把
  SQL 猜落到宿主库。
- **兼容版本**：声明有依据的 `kernel_api_min`（同主版本向上兼容）；`kernel_api_max` 仅
  在出现真实不兼容边界时划定，禁止凭空填写 `1.9.9`；无依赖时省略 `requires` 字段。
- **对象所有权红线**：宿主在 `sand_system_plugin_object`（唯一键：`database_identity` +
  `schema_name` + `object_type` + `object_name`）登记每个经验证迁移实际创建的对象；
  **禁止通过插件自报的 `table_prefix`、`residue.data_tables` 或现场表名匹配授予删表权**。

## 13. 路由、权限、错误码、扩展点命名与保留字规则

| 维度 | 业务插件格式 | 示例（`sand-ai`） |
| --- | --- | --- |
| 后端路由前缀 | `/api/admin/v1/plugin/<app>/` | `/api/admin/v1/plugin/sand-ai/` |
| 前端路由前缀 | `/plugin/<app>/` | `/plugin/sand-ai/` |
| 权限码域 | `sand_<stem>:<resource>:<action>` | `sand_ai:provider:index` |
| MCP 工具名 | `sand_<stem>_<name>` | `sand_ai_search` |
| 业务错误码 | `SAND_<STEM_UPPER>_<CODE>` | `SAND_AI_QUOTA_EXCEEDED` |
| 扩展点标识 | `sand_<stem>.<slot>` | `sand_ai.workbench_card` |
| 数据库表前缀 | 宿主按词干计算 `sand_<stem>_` 并核对清单 | `sand_ai_` |

- **保留字禁止清单**：`system`、`host`、`sandadmin`、`sand-admin`、`core`、`kernel`、
  `plugin`、`plugins`、`default`、`pgsql`、`mysql`、`public`、`admin`、`api`、`setup`、
  `health`、`auth`、`mcp`、`security`、`lifecycle` 及其前缀 `sand_system_`、`sand_host_`、
  `sand_core_`、`sand_kernel_` 均禁止被业务插件占用（命中返回 `422 PLUGIN_NAMESPACE_RESERVED`）。
- **跨插件冲突规则**：规范化后的 `app`、词干、表前缀、路由前缀、权限域、MCP 工具名与
  错误码必须全实例唯一；禁止前缀包含关系；已卸载但保留数据的插件词干与表前缀持续受保护。

## 14. 运行时版本与不可变 `assembly` 装配代次协议

- **装配落位**：构建期装配产物落位 `server/config/plugin/sandadmin/assembly/`，由固定
  配置 `server/config/plugin/sandadmin/assembly.php` 指向当前激活代次；仅在允许构建且
  具备独立可写卷的环境使用 `server/runtime/assembly/`；生产不可变部署全程只读加载。
- **代次清单**：每一代不可变目录必须完整包含 `assembly-manifest.json`（含 `release_id`、
  `kernel_version`、`kernel_api_version`、`generator_version`、`host_contract_sha256`、
  `plugin_set_sha256`、`plugin_versions`、`plugin_manifest_sha256`、`artifact_paths`、
  `artifact_sha256`、`build_kind` 及生产签名）以及 `routes.json`、`plugin-routes.json`、
  `permissions.json`、`permission-tree.json`、`errors.json`、`mcp-tools.json`、
  `connection-budget.json`、`frontend-manifest.json`、`translations/` 与静态
  `PluginHttpInvoker.php`。
- **宿主文件登记**：清单字段 `host_file_sha256`（宿主相对路径 → SHA-256，纳入签名）必须
  登记 `config/` 与各 `plugin/*/config/` 下全部 PHP 文件、自动加载文件和启动回调类文件；
  启用装配后只按该集合逐个加载配置与路由，不扫描目录，注解路由不生效。
- **启用开关**：仅由 `assembly.php` 的字面量 `enabled` 决定；激活指针、激活路径、环境变量与
  目录存在性均不能启用装配，宿主写明 `false` 时一律关闭。
- **fail-closed 完整性门禁**：缺失清单、任一成员哈希不匹配、存在未登记路由入口或连接
  预算超限时拒绝激活与启动；生产环境取消回退扫描 `server/plugin/*/config/route.php`。
- **reload 与整实例替换边界**：已发布插件启停原则上无需 reload；纯 Worker 内路由/业务
  更新需 reload 并校验 Worker 上报的 `release_id`；主进程预加载类、Composer autoload、
  自定义 Worker、编译制品版本或长连接进程变化必须走整实例滚动替换。

## 15. 历史迁移接管（D01）、公开内核 API 面与开发 CRUD MCP

- **历史迁移接管（D01）**：冻结宿主旧 AI 迁移 `0015–0040` 不再复用，宿主新迁移从 `0041`
  续编；普通插件不得声明退役编号区间。PG 老实例经独立工具 `sand-ai-migration-bridge`
  校验原始账本（严禁伪造或重写原始 checksum）、12 张表与 16 条权限映射（`ai:*` →
  `sand_ai:*`）后由独立 `sand-ai` 插件接管；MySQL 老实例登记为历史保留数据，核心继续
  运行，不启用 PG 专属插件，并提供独立导出至 PG 流程。
- **公开内核 API 面与双模边界（D04）**：权威分级清单见
  `server/plugin/sandadmin/contract/kernel-api-surface.json`。业务插件只允许依赖
  `stable_contract` 与 `controlled_service`，严禁直接依赖内核内部实现类或直查宿主原始表；
  1.0 完成 `KernelPaths` 统一路径与本地模式交付，严禁未发包内核进入 `server/vendor/`。
- **开发期 CRUD MCP 自动剔除**：开发期 CRUD MCP 属 1.x 核心能力（不依赖 SandAI），
  严格执行三档操作权限与人机分离；生产构建包必须整链自动剔除，验收标准为开发 MCP 路由、
  工具、CRUD 执行入口与开发配置残留全部为 0。
