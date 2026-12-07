完成了 B17 不支持清单与部署文档、N-o 支持周期与弃用政策、N-e AGENTS.md/文档改写剩余项，三项合开一张 ready PR：https://github.com/supdger/sandadmin/pull/164 。本地快档和 GitHub merge-gates 都通过，reviewer 复审总结论 PASS。PR 没有合并；`dependency-audit` 仍因既有 `phpmailer/phpmailer <7.4.0` 漏洞告警失败，和本次纯文档改动无关。

## 交付物

- PR：<https://github.com/supdger/sandadmin/pull/164>（ready，未合并）
- 分支：`docs/step1-noncore-docs-1206`
- 最终提交：`3f938921d7a0bed8b08febfa9451f30f67bcdaaa`
- 改动文件：`README.md`、`DEPLOYMENT.md`、`SUPPORT.md`、`AGENTS.md`、`server/README.md`、`web/README.md`

## 三项完成情况

1. **B17：完成。** `README.md` 增加能力与边界速览表、明确不支持清单；`DEPLOYMENT.md` 写支持矩阵、部署边界、原因与替代方案、单/多实例、迁移回退、插件安装升级与上线前核对。覆盖 PostgreSQL 15+、MySQL 8.4 LTS+、分布式数据库暂不支持、框架内核不做多租户/分库分表/分布式事务等要求。
2. **N-o：完成。** 新增 `SUPPORT.md`，写 0.x/1.x 版本线、维护期与安全修复期、PHP/PostgreSQL/MySQL/SQLite/Redis 矩阵、deprecated/retired/removed 语义和弃用流程。当前 0.x 安全修复对象已与 `SECURITY.md` 对齐：最新正式发布版接收安全修复，具体版本号以 `SECURITY.md` 为准。
3. **N-e：完成。** `AGENTS.md` 与 `server/README.md` 补齐 sand-core legacy、sand-package 下线并由内核 PackageOps 承接、插件契约指路、`extra.sandadmin.frontend-path`/`sand-publish`/zip 拷贝 `sandadmin-artd/` 目录树退役标注；`README.md` 改掉 0.x 双前端和双安装器叙述；`web/README.md` 统一 Node 24 LTS 口径。

## 验证证据

- 免费模型核对：开工前已在 `~/agent-work/assistant/models.txt` 核对 `swe-2-1-high` 标为 Free；全程未使用收费模型、ChatGPT CLI 或 Antigravity。
- 本地快档：最终 HEAD 上 `PHPRC=/tmp/sandadmin-php-ini tools/pre-merge.sh --fast` 通过，结尾“全部门禁通过”。该 PHPRC 只在仓库外临时把本机 PHP CLI `memory_limit` 从 128M 调到 512M；不改仓库。前一轮修正后按本机默认 128M 跑同一脚本时，PHPStan worker 曾因内存上限崩溃，其余项目仍跑完且 PHPUnit unit 通过。
- 首轮本地 `tools/pre-merge.sh --fast` 也曾完整通过；修正 reviewer 指出的两处文档问题后，最终以当前 HEAD 的上述快档结果为准。
- GitHub Actions：`merge-gates` 在最终提交 `3f93892` 的 push 与 pull_request 两个事件均为 success；其中快档、phpunit、phpstan、security-regression、PostgreSQL 15/17 集成、MySQL 8.4 集成均通过。
- PHPUnit unit：1303 tests / 9432 assertions OK。
- 前端：pnpm frozen install、`tsc --noEmit`、eslint、vitest 通过；vitest 为 125 个测试文件、536 passed、2 skipped。
- 命名自查：`python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt README.md DEPLOYMENT.md SUPPORT.md AGENTS.md server/README.md web/README.md` 通过；`git diff --check` 通过。
- `dependency-audit` 在 PR 上失败，原因是 2026-12-04 报告的 `phpmailer/phpmailer <7.4.0` 系列漏洞；本次任务只许改文档，未改 lockfile 或依赖，其他同期分支也同样失败。

## reviewer 结论

reviewer 第一轮 REJECT，指出两处阻断：`SUPPORT.md` 与 `SECURITY.md` 的当前 0.x 安全支持口径不一致、`server/README.md` 写了不存在的 `server/install/` 目录。已修正并推送后，reviewer 复审逐项结论为 B17 PASS、N-o PASS、N-e PASS、任务边界/禁区 PASS、文档准确性 PASS，总结论 **PASS**。

## 边界确认

- 只改 Markdown 文档；未改业务代码、配置实现、迁移或 lockfile。
- 未建数据库。
- 未触碰 PR #95/#121/#147/#148/#149 的路径。
- 未触碰 pet_retail 和进销存。
- 未 force push，未使用 `--no-verify`，未合并 PR。

## 待老板/法务/后续流程事项

- CLA/DCO 和个人信息合规仍属待老板/法务定案事项，本次未动。
- 内核 API 精确 `deprecated → remove` 窗口长度在 v4 材料中仍标为未定；文档按已定兜底写成“不得未明示窗口即移除，窗口随发行包清单或 Release Notes 明示”，并保留插件扩展点至少提前一个大版本公布的产品口径。
- 本次改了 `AGENTS.md`，项目自描述规范原则上会触发 AI 盲测；但本任务明确限制唯一子代理为 reviewer 且不得再开会话，所以未执行盲测，需后续验收记录如实登记。

## 待申请收费模型

无。本任务没有因模型能力缺口而需要申请收费模型的环节。

=== RUN COMPLETE ===
