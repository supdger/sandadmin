# 任务（已批准使用 Opus 5.5）：SandAI 核心引擎归位与律序就绪扩展

## 铁律
1. 本任务已获老板明确批准使用 Devin Local `claude-opus-5-5-medium` 执行核心编码；**严禁调用任何子代理**。
2. 严禁擅自起独立 MySQL/PG 容器或改动 `/Users/code/htdocs/shenghai/sh-demo` 数据；严禁把未发 Packagist 代码放进 `vendor/`；严禁触碰 `pet_retail`、进销存、`brain6`；结束前必须清理全部临时文件、日志、`output/`。
3. SandAI 是 SandAdmin 1.x 的**内置核心能力**（不拆成独立插件，代码归位在 `server/plugin/sandadmin/src/Module/Ai/` 与对应配置/迁移目录）。

## 目标仓库与分支
- 仓库：`supdger/sandadmin`（使用本机干净工作区如 `~/agent-work/pub-sandadmin` 或独立 worktree，先 `git fetch origin`）
- 拉取 `origin/refactor/1x-webman-host-and-plugin-1218`（PR #221，已完成 Webman 宿主归位）作为基线，创建新分支：`feat/sandai-core-engine-1218`
- 同时参考 `origin/feat/sandai-real-provider-tools-1214`（PR #208）中已实现的 SandAI 后端代码，避免重复造轮子。

## 必须完成的核心引擎工作（为律序等业务插件提供稳定、安全、高性能的 AI 底座）
1. **将 PR #208 的 SandAI 后端完整迁入新 `server/plugin/sandadmin/` 架构**
   - 多模型供应商管理（OpenAI 兼容含 DeepSeek/OpenRouter、Anthropic Messages API）、API Key 宿主信封加密按组织绑定落库（接口只返 `has_key` / `key_last4`）、连通性探测、SSRF 防护与 DNS 钉住。
   - `/api/admin/v1/ai/providers` 与 `/api/admin/v1/ai/conversations` 完整契约路由、会话 CRUD、消息游标分页、Token 用量统计与雪花 ID 字符串输出。
   - 真实 SSE 流式对话（`delta`、`tool_start`、`tool_result`、`a2ui`、`error`、`done`），上游限流/超时/断连时安全关流并释放定时器与 socket（常驻内存零泄漏）。
   - A2UI v1.0 安全子集校验器（`Card/Column/Row/List/Text/Divider/Button`）与内置 4 个只读诊断工具。
   - 双库（MySQL 8.4 + PostgreSQL）兼容迁移与回退文件，确保迁移序号与 #221 连续无冲突。
2. **补齐律序及业务插件急需的两项核心扩展接口**
   - **可插拔 AI 工具与 Agent 注册中心**：提供清晰的插件注册接口（`AiToolRegistry` / `AiAgentRegistry`），允许外部业务插件（如未来的律序插件）声明自定义业务工具（带 JSON Schema、权限码、读写分级、审计脱敏）与领域 Agent（自定义系统提示词、绑定工具白名单、默认模型配置），且每次调用强制经过 `AiToolSandbox` 鉴权与审计。
   - **统一知识库 / 检索接口契约（Knowledge / RAG Provider Interface）**：定义清晰的知识库集合与文档切片检索抽象接口（支持按组织/业务作用域隔离与元数据过滤），内置基础数据库/全文检索默认实现并预留向量检索引擎扩展点，让律序插件可直接接入法规/案卷知识库检索并在对话中返回引用来源。
3. **验证与交付**
   - 跑通 `php -l`、PHPStan、PHPUnit（含新增 AI 核心单元测试与工具/知识库注册测试）、契约一致性检查。
   - 清理所有临时文件与日志，推送分支 `feat/sandai-core-engine-1218` 到 `supdger/sandadmin`，向 `refactor/1x-webman-host-and-plugin-1218`（若 #221 已合入则向 `main`）创建 PR。
   - 在 `RESULT.md` 写明 PR 链接、新增核心接口说明（给律序和前端对接用）、测试结果，末行输出 `=== RUN COMPLETE ===`。
