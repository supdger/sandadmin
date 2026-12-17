# 插件开发指南

## 1. 用官方脚手架开始

在宿主仓库根目录执行：

```bash
php tools/plugin-scaffold/bin/sand-plugin-init /tmp/sand-oa \
  --app=sand-oa \
  --title=办公自动化 \
  --resource=record
```

参数规则：

- `--app`：`sand-` 开头的连字符小写插件标识，例如 `sand-oa`；
- `--title`：给人看的简体中文名称，不超过 80 字，不能包含引号、反斜杠或控制字符；
- `--resource`：第一张业务表使用的单数资源名，默认 `record`，可换成 `leave_request` 等小写蛇形名词；插件名与资源名不能长到让索引名超过数据库 63 字符上限。

生成后立刻检查：

```bash
php tools/plugin-scaffold/bin/sand-plugin-check /tmp/sand-oa
```

`sand-plugin-check` 会检查：是否引用已下线 `sand-package` 或旧鉴权中间件、是否缺成对 down 迁移、是否缺 `org_id` 索引、是否缺 MIT 许可证、是否缺严格类型声明、清单是否完整、双库迁移序列是否一致、前端是否按 Semi Design 与 `PluginModule` 挂载。

## 2. 标准目录

```text
sand-oa/
├── plugin.json
├── manifest.json
├── LICENSE
├── README.md
├── composer.json
├── package.json
├── phpunit.xml.dist
├── tsconfig.json
├── vitest.config.ts
├── test-support/
│   └── host/
├── contract/
│   └── openapi.yaml
├── migrations/
│   ├── 0001_create_record.sql
│   ├── 0001_create_record.down.sql
│   └── mysql/
│       ├── 0001_create_record.sql
│       └── 0001_create_record.down.sql
├── server/
│   ├── src/
│   │   ├── Controller/
│   │   ├── Repository/
│   │   ├── Service/
│   │   └── PluginLifecycle.php
│   └── tests/
│       └── Integration/
└── web/
    ├── index.tsx
    ├── types.ts
    ├── api/
    ├── components/
    ├── locales/
    └── pages/
```

说明：

- `manifest.json` 是 PackageOps 与宿主加载器消费的权威清单；
- `plugin.json` 是开发者侧清单入口，必须与 `manifest.json` 逐字节一致；
- `LICENSE` 必须是 MIT 许可证；
- `contract/openapi.yaml` 是插件接口、权限码和错误码契约来源；
- `server/` 与 `web/` 是源码权威；发行 zip 不带 `vendor/`、`node_modules/`；
- `test-support/host/` 只是本地测试用的宿主接口类型占位，让插件仓能独立跑 Vitest 与 `tsc`；真实运行时仍由宿主提供统一 `adminClient` 和权限 hook。

## 3. manifest 最小写法

```json
{
  "app": "sand-oa",
  "version": "0.1.0",
  "license": "MIT",
  "kernel_api_min": "1.0.0",
  "kernel_api_max": "1.999.999",
  "databases": ["mysql", "pgsql"],
  "frontend": {
    "entry": "web/index.tsx",
    "route_prefix": "/plugin/sand-oa"
  },
  "migrations": {
    "path": "migrations",
    "sequence": ["0001_create_record"]
  },
  "menus": [
    {
      "key": "home",
      "path": "/plugin/sand-oa",
      "title": "办公自动化",
      "title_key": "menu.home",
      "permission": "sand_oa:record:read",
      "sort": 100
    }
  ]
}
```

规则：

- `app`、表前缀、权限码域段、路由前缀要同源；
- `kernel_api_min` 与 `kernel_api_max` 必须是同主版本区间；
- 默认 `databases` 同时包含 `pgsql` 与 `mysql`；
- 没有插件依赖时不要写空对象 `requires: {}`，应整个省略 `requires` 字段；
- 菜单、任务、搜索等扩展位只在这里声明，不用 SQL 插行。

## 4. PackageOps 生命周期正确理解

插件不提供自己的安装器。生命周期由宿主 PackageOps 统一控制：

1. 验签和来源证明；
2. 校验 SHA-256、kernel API 区间、数据库声明、插件依赖和 SBOM；
3. 解包到受控暂存区；
4. 执行声明式迁移；
5. 编译并登记扩展点；
6. 重跑中间件链和契约检查；
7. 写入生命周期账本与审计。

插件能做的是提供清单、迁移、扩展点处理器和停用前检查/用户交接结果。脚手架里的 `PluginLifecycle.php` 是这些扩展点的代码骨架，不是安装钩子，更不能在解包时自动执行。

当前主线有一处要知道的落地差异：PackageOps 包检查器已经能识别 `migrations` 声明，但迁移执行器尚未完全开放，声明了 `migrations` 的 zip 会被当前检查器拒绝。脚手架仍按 1.x 目标契约生成迁移，因为这是插件开发的正确源码形态；实际安装验收前必须确认所使用宿主版本已经开放插件迁移执行器。不要为了让旧检查器通过而删除迁移或退回 `install.sql` 三件套。

## 5. 数据表写法

脚手架生成的第一张表包含：

- `id bigint`：雪花主键，应用层发号；
- `org_id bigint`：组织隔离号；
- `title`、`state`：示例业务字段；
- `created_by`、`updated_by`：操作人；
- `create_time`、`update_time`、`delete_time`：审计三件套；
- `ix_<table>_org_id`：组织索引。

写新业务表时逐条核对：

- 表名 `sand_<插件词干>_<单数名词>`；
- 列名小写蛇形，不用自造缩写；
- 时间点用 `*_time`，日期用 `*_date`；
- 状态启停用 `status`，流程状态用 `state`；
- 索引和约束前缀为 `uk_`、`ix_`、`fk_`、`ck_` 加完整表名；
- 每份迁移只动本插件前缀的表；
- 不出现 `sand_system_*`、`GRANT`、`CREATE FUNCTION`、`COPY ... PROGRAM`、`LOAD DATA`；
- 删除类变更按 expand/contract 拆版本，不在一份迁移里直接毁数据。

## 6. `org_id` 多组织隔离

`org_id` 是插件业务数据边界，不是宿主内核多租户开关。标准写法：

1. 产品侧请求先进 SandIAM 认证；
2. SandIAM 或框架租户上下文提供者把组织号写入 `RequestContext`；
3. 控制器只从上下文拿组织号，不自己解析令牌、不信请求头、不信表单里的 `org_id`；
4. 服务层把组织号作为必填参数传给仓储；
5. 仓储所有查询都带 `org_id = :org_id`；
6. 写返回前按同一组织回读；
7. 后台任务、导出、 webhook、MCP 工具也必须带同样边界。

禁止：

- 插件自己造租户上下文；
- 先查出来再在 PHP 里过滤；
- 用 `org_id` 请求参数覆盖上下文；
- 为方便测试写“查全部组织”的旁路；
- 把组织数据类工具直接挂到框架 MCP 高危或机器通道。

## 7. 接口写法

后台接口统一挂：

```text
/api/admin/v1/plugin/<app>/...
```

示例：`/api/admin/v1/plugin/sand-oa/records`。

规则：

- 路径全小写连字符，资源用复数；
- 查询参数与 JSON 字段小写蛇形；
- 雪花 ID 输出字符串；
- 分页用游标：`cursor` + `next_cursor`，增长表不用深 `OFFSET` 和全量 `COUNT(*)`；
- 权限码用 `<域>:<资源>:<动作>`，例如 `sand_oa:record:read`；
- 契约声明写在插件 `contract/openapi.yaml`，`x-permission` 是权限点来源；
- 业务拒绝使用契约错误码，不自己拼另一套错误形状。

## 8. PHP 后端写法

所有 PHP 文件第一组声明必须含：

```php
declare(strict_types=1);
```

骨架分层：

- `RecordController`：接收组织号、游标、标题等参数，调用服务；
- `RecordService`：业务校验、雪花发号、事务和权限内业务规则；
- `RecordRepository`：仓储接口；
- `DbalRecordRepository`：DBAL 实现，显式列出字段，参数绑定；
- `SnowflakeGenerator`：发号接口，实际实现由宿主或插件基础设施注入。

不要在常驻进程里存请求态。服务可以长寿命，但组织号、账号号、请求号都必须作为方法参数传入。

## 9. 前端写法

`web/index.tsx` 默认导出 `PluginModule`：

```ts
const pluginModule: PluginModule = {
  code: 'sand-oa',
  permission: 'sand_oa:record:read',
  routes,
  locales: { 'zh-CN': zhCN },
};
```

页面规则：

- 使用 `@douyinfe/semi-ui`；
- 词条放 `web/locales/zh-CN.ts`，注册进 `plugin-sand-oa`；
- API 调用走宿主统一 `adminGet` / `adminPost` 封装，Cookie 凭据、信封解包、错误码和幂等键由同一处处理；
- 不把 token 写进 localStorage、sessionStorage 或响应体；
- `id` 始终按字符串处理；
- 页面入口权限由 `PluginModule.permission` 和宿主菜单下发共同控制；
- 按钮级显隐用 `PermissionGuard`，但它只是体验层，后端仍必须鉴权。

当前宿主收集器要求安装后的插件目录里存在 `plugin-web/<app>/`。打包时把插件仓 `web/` 内容放进这个位置；不要把源码手工复制进宿主 `web/src/plugins/` 后当作发布流程。

## 10. 接入 sand-workflow 审批流

`sand-workflow` 是独立插件，不是内核的一部分。业务插件接审批流时按“插件间契约”处理：

1. 在 manifest `requires` 声明真实依赖，例如 `"sandworkflow": "1.0.8,1.999.999"`；版本区间必须按实际已发布契约填写，不要照抄示例。
2. 只调用 sand-workflow 已冻结并公开的 API、SDK 或事件契约。
3. 不读、不写 sand-workflow 的表，不猜它的内部状态字段。
4. 业务表只保存流程实例号、当前业务状态和必要冗余展示字段；流程定义、节点、审批人归 sand-workflow。
5. 发起审批的写操作要幂等：业务单据号加流程发起请求号，重复提交不能产生两条流程。
6. 审批结果回流只经公开回调或事件契约；处理程序必须可重入、可重试。
7. 没有安装或未启用 sand-workflow 时，业务插件要给出清楚的功能不可用提示，不能静默降级成无审批通过。

## 11. 接入 SandIAM

SandIAM 管产品侧组织、身份、应用授权和令牌。标准边界：

- 后台管理页身份仍走内核会话与 v1 权限码；
- 产品侧接口身份走 SandIAM 令牌；
- 组织号由框架租户上下文注入，不能由业务插件自己验令牌或解析；
- 权限、审计、高危操作仍按宿主同一套权限码和审计落点；
- 插件不创建第二套用户、组织、角色或授权表。

如果业务需要“组织管理员”“成员”“外部人员”等产品侧角色，先确认这些概念是否已经由 SandIAM 公开契约提供；没有再设计本插件私有扩展，并把契约冻结后再写代码。

## 12. 测试要求

骨架带两类测试：

- `server/tests/Integration/*Test.php`：PHPUnit 真库测试，使用 `SAND_PLUGIN_TEST_DB_URL` 指向已执行迁移的测试库，不用内存替身冒充数据库；安装依赖后用 `composer test` 运行；
- `web/pages/*.test.tsx`：Vitest + Testing Library 测试页面行为；安装依赖后用 `pnpm typecheck` 与 `pnpm test` 运行。

提交前最低执行：

```bash
php tools/plugin-scaffold/bin/sand-plugin-check <插件目录>
```

在宿主仓库交付脚手架本身时还必须执行：

```bash
php tools/check-test-integrity.php
bash tools/pre-merge.sh --fast
python3 tools/naming_check.py code
```

业务插件合并前还应按自己的 CI 跑 PHP 语法、PHPUnit、前端 typecheck/lint/test、双库迁移“升级 → 回退 → 再升级”。发布包必须带真实 lockfile、CycloneDX SBOM 和签名。

## 13. 打包前检查清单

- [ ] `plugin.json` 与 `manifest.json` 逐字节一致；
- [ ] `LICENSE` 是 MIT；
- [ ] 没有 `sand-package`、`CheckLogin`、`CheckAuth` 引用；
- [ ] 没有 `vendor/`、`node_modules/`、安装器、更新器、网页终端；
- [ ] 每份迁移有成对 down，PostgreSQL 与 MySQL 序列一致；
- [ ] 增长表主键是雪花 `bigint`，接口输出字符串；
- [ ] 业务表有 `org_id` 与组织索引，查询全部带组织边界；
- [ ] PHP 文件全部 `declare(strict_types=1)`；
- [ ] 菜单、权限、任务等只走 manifest 扩展点；
- [ ] 前端只用 React + Semi Design 单栈；
- [ ] lockfile、SBOM、签名、来源证明齐全；
- [ ] 在隔离宿主完成真实安装、升级、核心业务路径和卸载验收。
