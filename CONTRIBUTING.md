# 贡献指南（Contributing）

感谢参与 SandAdmin。本文说明贡献许可、DCO 签署、开发流程与 Pull Request 要求。
提交贡献前也请阅读仓库根目录 `AGENTS.md`、`SECURITY.md` 与 `CHANGELOG.md`。

## 许可证口径

- 本仓库及保留的上游源代码遵循根目录 `LICENSE` 中的 MIT 许可证；上游来源与
  第三方署名见 `NOTICE`。
- 除非文件头另有声明，提交到本仓库的贡献按 **inbound = outbound** 口径处理：
  贡献者以其有权提交的范围内，按同一 MIT 许可证授权本项目使用和再分发。
- 不要删除或改写既有版权、许可证、署名或上游来源声明。引入第三方代码、文档、
  词表或生成物时，必须先确认许可证兼容 MIT，并在合适位置保留署名；构成实质
  第三方内容时同步更新 `NOTICE`。
- 新源码文件按仓库现有风格保留版权行与 `SPDX-License-Identifier: MIT`；
  纯文档、配置或生成文件按邻近文件惯例处理。

## Developer Certificate of Origin（DCO）

本项目采用 Developer Certificate of Origin 1.1，不采用单独 CLA。每个提交都必须
带有 `Signed-off-by` 行，表示提交者确认自己有权按本项目许可证提交该贡献。

使用 `git commit -s` 生成签署行，例如：

```bash
git commit -s -m "docs: update contribution guide"
```

提交信息末尾会形成：

```text
Signed-off-by: Your Name <you@example.com>
```

要求：

1. `Signed-off-by` 的姓名和邮箱应能对应提交者本人或其所在组织授权的公开身份；
   不要使用他人身份签署。
2. 一个 PR 中的所有提交都要签署。缺失时在推送前用交互式 rebase 或
   `git commit --amend -s --no-edit` 补齐；已经推送的分支如需改写历史，先与
   维护者确认，并按本仓库「不 force push」的默认规矩处理。
3. 合并、回滚、依赖升级、文档修正和 AI 辅助产出同样需要签署；使用 AI 工具
   不改变提交者对内容、许可证和 DCO 的责任。

### DCO 1.1 原文

```text
Developer Certificate of Origin
Version 1.1

Copyright (C) 2004, 2006 The Linux Foundation and its contributors.

Everyone is permitted to copy and distribute verbatim copies of this
license document, but changing it is not allowed.

Developer's Certificate of Origin 1.1

By making a contribution to this project, I certify that:

(a) The contribution was created in whole or in part by me and I
    have the right to submit it under the open source license
    indicated in the file; or

(b) The contribution is based upon previous work that, to the best
    of my knowledge, is covered under an appropriate open source
    license and I have the right under that license to submit that
    work with modifications, whether created in whole or in part
    by me, under the same open source license (unless I am
    permitted to submit under a different license), as indicated
    in the file; or

(c) The contribution was provided directly to me by some other
    person who certified (a), (b) or (c) and I have not modified
    it.

(d) I understand and agree that this project and the contribution
    are public and that a record of the contribution (including all
    personal information I submit with it, including my sign-off) is
    maintained indefinitely and may be redistributed consistent with
    this project or the open source license(s) involved.
```

## 开发流程

1. **先对齐范围**：普通文档和小修复可直接开分支；涉及架构、接口、权限、
   数据表、迁移、插件契约、安全或发布流程的改动，先在 Issue/讨论中确认方案。
2. **从最新 `main` 建分支**：使用主题明确的功能分支，例如
   `docs/contribution-dco`、`fix/user-export-csv`。不要直接在 `main` 上提交。
3. **按仓库约定开发**：
   - 后端先读 `.agents/skills/sandadmin1x-backend/`；前端先读
     `.agents/skills/sandadmin1x-frontend/`；插件先读
     `.agents/skills/sandadmin1x-plugin/`；流程先读
     `.agents/skills/sandadmin1x-ai-loop/`；
   - 接口契约以 `contract/openapi.yaml` 为源，生成产物用
     `php tools/contract-build` 维护，不手改生成物；
   - 数据库改动按迁移规矩提交升级与回退脚本，不直接改已发布迁移；
   - 新文件注释用简体中文，命名按 `tools/naming_check.py` 与
     `tools/naming-terms.tsv`。
4. **不提交秘密**：不得提交 `.env`、真实令牌、密码、私钥、连接串、客户数据
   或包含这些内容的日志/截图。
5. **保持改动聚焦**：一张 PR 只解决一个清楚主题；重构、格式化、依赖升级
   与业务修复尽量分开。

## 测试与本地检查

按改动范围选择验证，不要只写「未测试」：

- 后端依赖：`cd server && composer install`；
- 后端单元：`cd server && vendor/bin/phpunit -c plugin/sandadmin/phpunit.xml.dist --testsuite unit`；
- 静态分析：`cd server && vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --no-progress`；
- 前端：`cd admin-web && pnpm install --frozen-lockfile`，再按范围执行
  `pnpm typecheck`、`pnpm lint`、`pnpm test`；
- 合并前快档：`tools/pre-merge.sh --fast`；
- 命名词表：按 `tools/naming_check.py` 脚本头部用法运行对应
  `sql|code|notes|terms` 子命令。

涉及数据库迁移、插件生命周期、安装升级或跨 PostgreSQL/MySQL 行为时，除快档外
还要按 `tools/pre-merge.sh --full` 或维护者指定的矩阵补齐证据。不能本地验证时，
在 PR 中写明缺口、原因和替代验证方式。

## Pull Request 要求

PR 默认开 **ready PR**；只有确实还在施工、且需要提前讨论时才开草稿。正文至少写清：

- 目的与范围：解决什么问题，不解决什么问题；
- 改动清单：按文件或模块列出；
- 验证证据：实际执行过的命令、结果、测试环境；截图仅作补充，不替代命令输出；
- 风险与回退：数据迁移、兼容性、权限、安全、发布物影响；
- 文档与变更记录：用户可见行为变化是否已同步文档和 `CHANGELOG.md`。

合并前要求：

- 所有提交都有 DCO `Signed-off-by`；
- CI 必需检查通过，本地快档或维护者认可的等效证据齐全；
- 审查意见已处理或明确回复；
- 不由作者绕过评审合并自己的 PR；不使用 `--no-verify` 跳过钩子；
- 不改写已推送公共分支历史，确需整理历史时先取得维护者明确同意。

## 安全报告

安全漏洞不要在公开 Issue 或 PR 中报告细节。请按 `SECURITY.md` 的私密渠道报告；
贡献者在修复公开前也不要在公开渠道披露复现细节。

## 变更记录

面向用户、部署者、插件作者或 API 使用者的可见变化，应在同一 PR 或发布准备 PR 中
更新 `CHANGELOG.md` 的 `[Unreleased]` 段；发布时再由维护者移入正式版本号。
内部重构、测试补充、纯拼写修正且不改变行为的改动通常不需要记录。
