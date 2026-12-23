# SandAdmin 1.x 开发 MCP 一页接入卡

这页给人看。目标是让外部 Agent 在本地开发机上只读看清现状、产出蓝图；**落盘永远由人在确认台批准**。

## 1. 前提

- 只在 SandAdmin 1.x 源码开发构建里使用：`server/.sand-dev-build` 存在，且 `server/build-manifest.json` 是 `{"build_kind":"development"}`。
- PHP 使用仓库要求的 8.4+，依赖已执行 `composer install`。
- 不要在生产环境接入。`APP_ENV=production`、生产标记或编译制品会直接拒绝启动。

## 2. 接入

复制示例配置：

```bash
cp .mcp.json.example .mcp.json
```

**Claude Code** 可以直接读项目根目录 `.mcp.json`。其他支持 MCP stdio 的客户端（含 Codex、Devin 类 Agent 环境）登记的命令相同：

```bash
php server/bin/sand-dev-mcp
```

Codex 使用 TOML 配置时可写成：

```toml
[mcp_servers.sandadmin-dev]
command = "php"
args = ["server/bin/sand-dev-mcp"]
```

如果客户端不以仓库根目录作工作目录，把相对路径改成绝对路径。不要为了让服务启动而覆盖 `APP_ENV`；生产形态必须拒绝启动。

## 3. 让 Agent 先读引导

把 `docs/mcp-dev-kit/AGENT_GUIDE.md` 交给 Agent，或让它读取 MCP Prompt：

```text
sand_dev_blueprint_flow
```

标准顺序固定为：**先探查 -> 出蓝图 -> 预检 -> 网页确认 -> 落盘校验**。

## 4. 三个只读探针

- `sand_dev_inspect_project`：目录规范、数据库配置摘要、模块和路由。
- `sand_dev_inspect_schema`：迁移目录和表结构摘要；不连数据库、不执行 SQL。
- `sand_dev_inspect_conventions`：权限码、字典、菜单、生成区/手写区规则。

## 5. 安全边界

- MCP 不提供写入工具，更不提供 AI 自批落盘工具。
- 生成区不能手改；蓝图落盘必须先由人确认。
- `DevWriteGuard` 发现手写区写入、人工修改、哈希不一致、共享文件锁竞争或覆盖旧迁移，会立即中止并给出差异文件路径。
