# AGENTS.md — SandAdmin 1.x

SandAdmin 是衍生自 SaiAdmin 6.x 的 Webman/Workerman 管理后台宿主。本文件只做路由：先读这里的硬规矩，再按任务加载 `.agents/skills/` 里的专项 skill。

## 目录铁律

- `server/` 保持标准 Webman 宿主：`server/plugin/sandadmin/src/` 是 1.x 内核权威源码，`server/app/` 只是宿主薄壳，`server/config/`、`server/public/`、`server/support/`、`server/start.php` 按 Webman 习惯装配运行。
- 前端唯一目录是 `admin-web/`，后端统一 `server/`，默认端口统一 `8791`；旧 0.x Vue 前端目录名禁止再作为目录名、配置值或新文档路径，旧前端不再承接任何新页面。
- 只有发布到 Packagist 并写进 `server/composer.json` 的标准 Webman 组件，才由 Composer 自动装进 `server/vendor/`；未发包代码一律放 `server/plugin/`，不手工塞进 `vendor/`。
- `server/plugin/` 是插件/未发包代码运行目录，不是 1.x 内核源码权威；内核新代码进 `server/plugin/sandadmin/src/`。
- 接口契约权威是 `contract/openapi.yaml` 与 `contract/api-conventions.md`；宿主迁移在 `server/plugin/sandadmin/database/migrations/`。

## 开发与验收铁律

- 面向人的配置、安装、后台页面与交互，以减少操作和顺手体验为最高标准；底层代码保持简单直接，只封装真实复用，禁止过度抽象。
- `.env` 只放环境差异项；固定框架配置和业务默认值放 `config/`，密钥由安装器自动生成，禁止要求人手搓密钥。
- 只在分支改，禁止直接改或推 `main`/`master`；不 force push、不 `--no-verify`、不合并自己的 PR。
- 开发严禁擅自起独立 MySQL/PostgreSQL 容器；只有自动化测试可以在受控 CI/测试脚本里使用 Docker。
- 任务结束必须清理全部临时截图、日志、报告、测试残骸和 `output/`；真实 `.env`、密钥、token 一律不进仓库。
- 所有交付必须经过真实生产部署，并按普通使用者视角人工验收全站页面；只通过单元测试、构建或接口冒烟不算交付完成。
- 合并前静态检查、编译/构建检查、测试三关全过；门禁细节读 `.agents/skills/sandadmin1x-ai-loop/references/delivery-loop.md`。
- 只 `git add` 具体文件，禁止 `git add -A` / `git add .`；每个提交必须带 DCO `Signed-off-by`。

## 项目级 CRUD MCP 有界例外

- 使用、开发或审查 `tools/crud-mcp/` 前必读 `.agents/skills/sandadmin1x-crud-mcp/SKILL.md`。
- 本例外只适用于该目录下的本地 stdio 开发工具；在它明确列出的项目探测、变更规划、受限源码生成、验证、未提交变更恢复范围内，作为更具体的项目级例外优先适用。R-2/R-6/老板规矩 8（拍板 A5）继续约束例外之外的所有行为，无法判定时按更严格解释。
- 硬边界不变：禁止网页表单代码生成器；禁止经运行期或生产实例生成源码；禁止绕过双库迁移、主键编号、门禁、人工审查与数据库操作授权；禁止注册为后台接口、生产 MCP 工具、插件运行期能力或发布制品。

## 学习基准

- Webman 官方文档：<https://www.workerman.net/webman>
- Webman 官方插件规范：<https://www.workerman.net/plugin/242>
- SaiAdmin 6.x 上游：<https://github.com/saithink/saiadmin/tree/6.x>

写后端、插件或前端前先对照官方 Webman 目录/插件模型和 SaiAdmin 6.x 的「最少操作、最少修改、最大效果」风格；不另造目录和安装流程。

## 必读 skill 路由

| 任务 | 先读 |
| --- | --- |
| 任何开发、文档、部署、验收或审查 | `.agents/skills/sandadmin1x-iron-rules/SKILL.md` |
| 接任务、分支、测试、合并、发版、验收 | `.agents/skills/sandadmin1x-ai-loop/SKILL.md` |
| 写/改 `server/` 后端、迁移、鉴权 | `.agents/skills/sandadmin1x-backend/SKILL.md` |
| 写/改 `admin-web/` 或插件前端 | `.agents/skills/sandadmin1x-frontend/SKILL.md` |
| 写/改/发包/安装插件；业务插件接 SandAI | `.agents/skills/sandadmin1x-plugin/SKILL.md` |
| 写/审设计或方案 | `.agents/skills/sandadmin1x-design-standard/SKILL.md` |
| 使用、开发或审查本地开发期 CRUD MCP | `.agents/skills/sandadmin1x-crud-mcp/SKILL.md` |
| 写/改本文件或项目自带 skill | `.agents/skills/sandadmin1x-ai-loop/references/project-selfdesc.md` |

`LEGACY-ABSORBED.md` 是老规则的仓内补充条款；读对应同步 skill 时必须一并遵守。命名细规用 `tools/naming_check.py` 与 `tools/naming-terms.tsv` 机械自查。

## 许可证

MIT；上游 SaiAdmin、Webman/Workerman 与第三方组件保留各自版权、许可证和 NOTICE 要求。
