# RESULT — 1.x 性能压测基线（2026-12-06）

本轮没有达成交付，也没有改仓库、没有开 PR、没有合并任何内容。开工门禁要求先确认 `swe-2-1-high` 在 `~/agent-work/assistant/models.txt` 里标为 Free；实际该文件是 2026-11-19 旧清单，查不到这个模型。当前会话日志只能证明模型 ID 解析为 `swe-2-1-high`，不能证明它免费；尝试用本机 Devin CLI 拉最新模型清单时连接 `server.codeium.com` 失败，所以无法补齐证据。按本目录 AGENTS.md「不是就停并写明」，本轮在动手前停止。阻塞点不是技术实现，而是免费模型身份缺少老板要求的本地证据。

## 已核对事实

- 本目录要求：整个任务只用免费的 `swe-2-1-high`；唯一允许的子代理是 `.devin/agents/reviewer.md`；遇到免费模型限速或配额提示立刻停。
- `~/agent-work/assistant/models.txt`：`swe-2-1-high` 无命中；文件时间 `2026-11-19 04:49`，早于本轮任务。
- 本机 Devin 日志：`~/.local/share/devin/cli/logs/devin_20261206-084208_56466.log` 记录 `model_input=swe-2-1-high resolved_model=SWE-2.1 resolved_model_uid=swe-2-1-high`，但无 Free/价格标记。
- Devin CLI 实路径存在于 `/Applications/Devin.app/Contents/Resources/app/extensions/windsurf/devin/bin/devin`；执行 `models list` 因连接 `https://server.codeium.com/exa.api_server_pb.ApiServerService/GetCliModelConfigs` 失败，未得到新清单。
- 未调用 Antigravity、Cursor、Claude/GPT/Fable/Opus/Astra/Sol/Fusion/lightning，未派任何子代理。

## 上次中断会话可复用材料（只读核对，未直接采用为最终结果）

旧目录：`~/agent-work/assistant/goal-perf-baseline-1202/`

- `repo-bench` 在分支 `feat/perf-baseline-1202`，当时基于 `origin/main` 250b815；有未提交改动：`server/config/stream.php`、`server/phpstan.neon.dist`，以及未跟踪的 `server/config/plugin/sandbench`、`server/tests/Perf/`、`server/tests/Unit/Perf/`、`server/tests/Unit/Infra/Runtime/RecycleEnvOverrideTest.php`。
- 旧证据目录已有 3 秒/10 秒 wrk 探测输出，可作为设计参考，但不能直接当本轮正式结果，因为对应改动未整理、未验收、未开 PR，且仓库 main 已前进。
- 旧探测样本（仅记录，不作为正式基线）：`/health/live` 10 秒约 29887.90 req/s，P50 1.12ms、P99 810.23ms，read socket errors 1619；插件路由 `/core/dev-login/available` 10 秒约 9753.62 req/s，P50 6.32ms、P99 66.53ms；4 个 webman worker RSS 约 26.6–29.1MB。
- 旧会话最终因免费模型 rate limit / weekly quota exhausted 中断，未交付 RESULT。

## 老板已定事项冲突检查

- 已读 `~/agent-work/grokbot/plan-xref-1117/老板已定事项总表.md`。
- 本轮未实施任何与其冲突的做法；尤其未碰 pet_retail、进销存、Cursor、数据库建库/建表/迁移，也未写登录、会话、权限、令牌、钱、审批、审计、数据隔离、框架内核和运行时代码。
- 因门禁停止，未进入 OpenSpec/改动单/PR 阶段。

## 未做事项

- 未更新 `supdger/sandadmin` main，未开分支，未整理压测脚本，未跑正式压测，未收集公开对标基准，未开 PR，未做 reviewer 独立核验。
- 前端改动：不适用（没有页面改动）；Semi MCP 调用记录：无。
- 截图：不适用（没有页面改动）；`shots/` 未产生交付截图。

## 待申请收费模型

本轮没有进入需要收费模型的实现或审计环节。若解除免费模型门禁后继续做，以下事项可能仍需申请收费模型：

1. 框架内核或运行时瓶颈修法设计/审查：建议 Fable 5.2 或老板指定审计模型，预计 1 次只读审计。
2. 若压测发现鉴权、权限、会话或运行时核心瓶颈，修复实现属核心功能，按规矩不能由免费模型直接写；建议 Opus/Fable 级模型，次数视瓶颈数量而定。

## 需要老板或值班助理先解除的阻塞

二选一：

1. 把最新的 Devin 模型清单写入 `~/agent-work/assistant/models.txt`，并确保其中 `swe-2-1-high` 明确标为 Free；或
2. 明确书面确认：即使 `models.txt` 旧清单没有该模型，本轮仍允许继续用当前会话的 `swe-2-1-high`。

拿到其中任一确认前，按本目录硬规矩不应继续施工。

## 模型记录

- 主 Agent：SWE-2.1 High / 实际解析 `swe-2-1-high`（本机 Devin 日志证据）；Free 标记：未能从指定 `models.txt` 核实。
- 子 Agent：未使用。

## 任务记录

- 已修改：仅本工作目录 `RESULT.md`；未修改仓库。
- 已验证：指定 `models.txt` 无 `swe-2-1-high`；当前 Devin 日志有模型解析记录；Devin CLI 在线模型清单拉取失败。
- 已提交/已部署：否。
- 未完成：全部性能基线交付，阻塞于免费模型证据门禁。

=== RUN COMPLETE ===
