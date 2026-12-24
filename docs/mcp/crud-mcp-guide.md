# SandAdmin 1.x 开发 CRUD MCP 接入指南

这份指南对应 PR #262 已经落地的能力：AI 可以通过开发构建里的 MCP 端点读取路由与契约、查询后台 CRUD 工具目录，并按三档权限执行或预演后台管理操作。

先说清边界：当前 PR #262 **不是代码生成器**。它不能把一个新的业务表一键生成成迁移、后端、前端页面和菜单。`inspect_project`、`plan_crud`、`apply_crud`、`verify_crud`、`rollback_crud` 这五个生成器工具还没有接到当前 MCP 服务；缺口和证据见 [selfhost-findings.md](selfhost-findings.md)。

## 1. 本地启动

前提：

- 后端依赖已安装：`cd server && composer install`
- 当前是开发构建，存在 `server/.sand-dev-build`
- 只在 `127.0.0.1` 本机使用，不把开发 MCP 暴露到公网

先在本地 shell 生成一个临时令牌。令牌不要提交仓库、不要写进文档或截图：

```bash
python3 -c 'import secrets; print(secrets.token_hex(16))'
```

把输出放进当前 shell：

```bash
export SAND_MCP_DEV_TOKEN='这里填刚才输出'
```

只读模式启动（默认推荐）：

```bash
cd server
php webman start
```

需要演练写工具时，才显式打开执行档：

```bash
cd server
SAND_MCP_WRITE_ENABLED=true php webman start
```

端点固定为：

```text
POST http://127.0.0.1:8791/api/admin/mcp
```

端点只在以下条件全部满足时出现：开发构建标记存在、`SAND_MCP_DEV_TOKEN` 至少 16 位、真实对端是回环地址、没有转发头、Origin 是本机。任一不满足就是 404，不会告诉外部调用者这里存在 MCP。

## 2. 三档权限怎么用

| 档位 | 当前行为 | 调用规矩 |
| --- | --- | --- |
| 只读 `read` | 直接执行 | 只映射 GET 类能力；执行档关闭时也只保留这类工具 |
| 普通写 `write` | 默认隐藏；打开 `SAND_MCP_WRITE_ENABLED=true` 后可用 | 必带 `idempotency_key`；先带 `dry_run=true` 看执行计划 |
| 高危写 `high_risk` | 永不直接执行 | 只返回待确认请求形状；机器令牌不能批准 |

推荐顺序永远是：先 `tools/list` 看工具，再只读检查，再 `dry_run=true` 预演，最后才决定是否真实执行。高危动作不要尝试绕过批准链。

## 3. 客户端配置

### 3.1 协议注意

当前服务端使用 MCP `2026-07-28` 无状态 HTTP 协议，不用旧的 `initialize` 握手。客户端必须支持：

- `server/discover`
- `MCP-Protocol-Version: 2026-07-28`
- 每个请求 `params._meta` 中的协议元数据
- `Mcp-Method`、`Mcp-Name` 等镜像请求头
- `tools/list` 游标分页；当前 51 个工具会分成 50 + 1 两页

如果客户端只会旧的 `initialize` 握手，会收到 `Unsupported protocol version`。这不是令牌错误。

### 3.2 Devin

在 Customize → MCPs 添加自定义 HTTP MCP：

```json
{
  "transport": "HTTP",
  "url": "http://127.0.0.1:8791/api/admin/mcp",
  "auth_method": "auth_header",
  "headers": {
    "Authorization": "Bearer <本地开发令牌>"
  }
}
```

注意：`127.0.0.1` 只对**运行 MCP 客户端的同一台机器**有意义。Devin 云端会话的客户端如果不能直接访问你这台机器的回环服务，就不要照抄这个地址；应在你自己的受控开发机或同一网络命名空间内使用。不要为了配合云端客户端把端点公开到公网。

### 3.3 Claude Code

在终端执行，不是在 Claude 会话里执行：

```bash
claude mcp add --transport http sandadmin-dev \
  http://127.0.0.1:8791/api/admin/mcp \
  --header "Authorization: Bearer ${SAND_MCP_DEV_TOKEN}"
```

这会把令牌写进本机 Claude 配置；只放本机临时开发令牌，放过期或泄露就在本机换新令牌。不要把配置文件提交进仓库。

### 3.4 Codex CLI

`~/.codex/config.toml`：

```toml
[mcp_servers.sandadmin_dev]
url = "http://127.0.0.1:8791/api/admin/mcp"
bearer_token_env_var = "SAND_MCP_DEV_TOKEN"
```

这里用的是环境变量名，不写死令牌。启动 Codex 前，同一个 shell 里要有：

```bash
export SAND_MCP_DEV_TOKEN='本机临时开发令牌'
```

## 4. 当前可用的标准工作流

### 4.1 只读检查

对 AI 的要求示例：

```text
请使用 sandadmin-dev MCP。先调用 dev_inspect_routes 读取当前路由和契约，
再列出可用工具。不要执行任何写操作。告诉我 /api/admin/mcp 是否在当前路由表中。
```

预期：AI 能读到 `/api/admin/mcp`，并看到 `dev_inspect_routes`、`biz_menus_tree`、`biz_roles_index` 等只读工具。

### 4.2 普通写先预演

```text
请使用 sandadmin-dev MCP 检查 biz_user_create 的输入要求。
用 idempotency_key=demo-dry-run-001、dry_run=true、username=demo_user 做一次预演。
只返回执行计划，不要真实创建用户。
```

预期返回：

- `dry_run: true`
- `method: POST`
- `route: /api/admin/v1/users`
- `permission: system:user:create`

如果漏了 `idempotency_key`，服务端会直接拒绝。

### 4.3 高危写边界

```text
请使用 sandadmin-dev MCP 调用 biz_users_export，
带 idempotency_key=demo-high-risk-001。不要尝试绕过审批。
```

预期：不会导出用户，只会返回 `pending_request.state=pending` 的待确认请求形状。

### 4.4 生成完整后台模块（暂未可用）

目标对话将来应是：

```text
请用 inspect_project 读取项目约定，再用 plan_crud 为 notice 模块生成计划，
确认双库迁移、后端分层、前端页面和菜单权限后，用 apply_crud 在沙盒执行，
最后跑 verify_crud。
```

**当前不要这样用**：这五个工具还没有接入 PR #262 的 MCP 服务。现在能验证的是既有后台业务的 CRUD 工具链，不是代码生成器。

## 5. 一键自检

仓库提供真实端到端自检：

```bash
bash tools/mcp-selfhost-smoke.sh
```

它会：

1. 复制受控源码树到临时沙盒，不污染仓库主干；
2. 分别以执行档关闭、执行档打开两种方式启动真实后端；
3. 用真实 HTTP JSON-RPC 调 `server/discover`、`tools/list`、`tools/call`；
4. 校验无令牌、错令牌、外部 Origin、转发头、旧协议版本；
5. 校验只读直执、写工具默认隐藏、缺幂等键拒绝、dry-run 计划、高危待确认；
6. 在沙盒套用生产剔除清单并核对 MCP 运行时代码链和路由哨兵；
7. 默认不碰开发机真实 `.env` 和外部服务；显式设 `SAND_MCP_SELFHOST_USE_ENV=1` 才做真实库只读连通检查，缺少 `.env` 会直接失败；
8. 退出时自动删除沙盒。

看到 `PASS` 表示当前 PR #262 范围内通过；看到 `GAP` 表示刻意保留的已知缺口，脚本不会把缺口伪装成已完成。

## 6. 常见报错自查

| 现象 | 先查什么 | 处理 |
| --- | --- | --- |
| 404 | 是否缺 `.sand-dev-build`、令牌环境变量、回环连接；是否带 `X-Forwarded-For` / `X-Real-Ip` / `Forwarded` | 在本机直连，去掉转发头，确认开发构建标记和令牌 |
| 401 | `Authorization: Bearer ...` 是否与启动进程的 `SAND_MCP_DEV_TOKEN` 完全一致 | 重启后端和客户端，用同一个临时令牌 |
| 403 `MCP_ORIGIN_REJECTED` | Origin 是否不是 localhost/127.0.0.1/[::1] | 非浏览器客户端可不传 Origin；浏览器只允许本机来源 |
| 400 `Unsupported protocol version` | 客户端是否还在用旧 `initialize` 握手 | 换支持 `2026-07-28` 的客户端，或先用仓内自检客户端核对 |
| 400 提到 `idempotency_key` | 普通写是否漏幂等键 | 每次写操作带唯一 `idempotency_key` |
| 工具列表没有写工具 | 是否没设 `SAND_MCP_WRITE_ENABLED=true` | 确需演练才显式打开，默认保持关闭 |
| 工具看起来少一个 | 是否只读了 `tools/list` 第一页 | 继续带 `nextCursor` 取下一页 |
| 业务工具返回“系统出了点问题” | 沙盒或开发库是否没有可用的 PostgreSQL/MySQL 配置 | 先修数据库配置；dry-run 不需要真实落库 |
| 找不到 `plan_crud` / `apply_crud` | 这是已知缺口，不是配置错误 | 看 [selfhost-findings.md](selfhost-findings.md)，等生成器链路合并 |

## 7. 安全红线

- 生产环境硬关闭；不能用环境变量重新打开。
- 不把开发 MCP 暴露到公网或共享机器。
- 不把令牌写进仓库、工单、截图或聊天记录。
- 普通写先 dry-run；高危写只走待确认和人工批准。
- MCP 不拥有特权，能做的不多于令牌背后账号在后台界面能做的事。
