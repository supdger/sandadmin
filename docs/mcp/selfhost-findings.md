# PR #262 开发 CRUD MCP 自举实测记录

日期：2026-12-22
分支：`feat/1x-mcp-selfhost-e2e-verification-1221`
基线：`feat/1x-s13-dev-crud-mcp-contract-and-prod-strip-1221`（PR #262）

## 结论

PR #262 当前落地的是「既有后台业务的 CRUD MCP 工具链」：工具目录、权限码映射、三档边界、幂等键、dry-run、高危待确认和生产剔除清单。它已经能被真实 HTTP JSON-RPC 调用。

PR #262 当前**没有**落地「一步生成前后端 CRUD 模块」的代码生成器。`inspect_project`、`plan_crud`、`apply_crud`、`verify_crud`、`rollback_crud` 在真实 `tools/list` 结果中不存在，因此不能宣称团队已经可以零手写样板代码生成完整后台模块。

## 已实测通过

验证命令：

```bash
bash tools/mcp-selfhost-smoke.sh
```

实测方式：脚本复制受控源码树到临时沙盒，真实启动 Webman 后端，用 HTTP JSON-RPC 调 MCP；没有使用替身服务或假响应。

通过项：

- `server/discover` 返回 `supportedVersions=["2026-07-28"]`，服务端身份是 `sandadmin / 1.x`。
- 执行档默认关闭时，`tools/list` 共 15 个工具，全部是只读工具；`biz_user_create` 和 `dev_run_phpunit` 不挂出。
- 显式设置 `SAND_MCP_WRITE_ENABLED=true` 后，`tools/list` 共 51 个工具：15 个只读、32 个普通写、4 个高危写。
- `tools/list` 需要分页：第一页 50 个，第二页 1 个；最后一个工具是 `biz_role_save_permissions`。
- `dev_inspect_routes` 真实直执成功，返回的当前路由包含 `POST /api/admin/mcp`。
- 无令牌和错令牌返回 401；外部 Origin 返回 403；带转发头返回 404；旧协议版本返回 400。
- 普通写缺 `idempotency_key` 被契约层拒绝。
- `biz_user_create` 带 `dry_run=true` 只返回 `method/route/permission` 执行计划，不调用真实写入。
- `biz_users_export` 只返回 `pending_request.state=pending`，没有直接执行高危导出。
- 在沙盒套用 `tools/strip-dev.php` 后，MCP 控制器、协议层、业务目录、三档内核、配置文件和 `/api/admin/mcp` 路由哨兵块均被剔除。

## 缺口 1：生成器工具不在当前 PR 内

### 复现

1. 按 PR #262 分支启动开发后端；
2. 打开 `SAND_MCP_WRITE_ENABLED=true`；
3. 调真实 `tools/list` 并取完全部游标分页；
4. 搜索下列工具：

```text
inspect_project
plan_crud
apply_crud
verify_crud
rollback_crud
```

### 实测结果

五个工具全部不存在。

### 定位

当前分支没有 `tools/crud-mcp/`。相关生成器底座在尚未合入本分支的 PR #243 / #246 中：

- PR #243：`tools/crud-mcp` 冻结 schema、公共契约、路径安全、工作区基线、事务与回滚引擎；
- PR #246：项目探测、规格归一计划器、候选文件构建器。

即使按 PR #246 分支文件清单看，也还没有看到这些能力接入 `McpController`、契约生成工具注册表或可调用的 MCP 工具面。因此「PR #262 已完成开发 CRUD MCP，团队可用它一步生成模块」这个前提不成立。

## 缺口 2：本自检环境未做真实数据库写入

脚本沙盒默认没有 PostgreSQL/MySQL 配置。为避免误写开发人员的真实库，本脚本只强制验证：

- 只读协议链路；
- 工具目录；
- 写操作契约校验；
- dry-run 执行计划；
- 高危待确认；
- 生产剔除。

它没有把真实业务数据写进数据库，因此不能把 dry-run 说成「真实落库 CRUD 已验收」。默认不复制开发机 `server/.env`，避免沙盒碰到真实外部服务；只有显式设置 `SAND_MCP_SELFHOST_USE_ENV=1` 时才复制它，并额外检查 `biz_menus_tree` 能否连通真实数据库，缺少 `.env` 会直接失败。即使显式启用，这也只是只读检查，且沙盒已关闭插件后台 worker，不会认领真实队列任务。

## 缺口 3：生产剔除尚未达到字面 100%

PR #262 自己的机器可读清单已标明留给 N11 的事项：

- `server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php` 仍保留；
- Composer classmap 消除未验证；
- admin-web 生成类型与 JS bundle 残留扫描未验证；
- dev trust-store 与脚手架入口扫描未验证；
- 生成物完整性清单需要与 N11 打包联动调整。

因此本次可以确认「MCP 运行时代码链和路由入口已按现有清单剔除」，但不能确认「生产包里 MCP 相关内容已经字面 100% 剔除」。

## 缺口 4：客户端协议兼容性要单独确认

当前端点只服务 MCP `2026-07-28` 无状态协议。旧式 `initialize` 握手会被拒绝，且请求必须带协议元数据与镜像请求头。接入 Devin、Claude Code、Codex CLI 前，应先运行：

```bash
bash tools/mcp-selfhost-smoke.sh
```

再按 [crud-mcp-guide.md](crud-mcp-guide.md) 配置客户端。若客户端不支持新版协议，问题在客户端协议兼容，不是令牌或权限配置错误。

## 建议后续顺序

1. 先合并或明确废弃 PR #242 / #243 / #246 所代表的生成器底座路线；
2. 把生成器五个工具接入与 PR #262 相同的契约生成、权限、安全和审计边界；
3. 再补真实「模块生成沙盒」闭环：计划、写入、契约构建、双库检查、前端类型检查、回滚；
4. 最后由 N11 打包链路消除生成物、Composer 与前端 bundle 残留，再把「100% 剔除」改写成已验收事实。
