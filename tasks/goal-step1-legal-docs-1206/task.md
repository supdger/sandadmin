只用免费 swe-2-1-high（开工先在 ~/agent-work/assistant/models.txt 核对它标为 Free），唯一子代理是本目录 reviewer，不用任何收费模型、ChatGPT CLI 或 Antigravity。

目标：收口 1.x 第一步“无库非核心”最后 2 项合规文档（老板 2026-12-06 拍板：采用 DCO，个人信息合规文档按框架当前真实字段出初版，许可证 MIT）：
1. N-j（N6）：采用 DCO（Developer Certificate of Origin 1.1），新增或完善 `CONTRIBUTING.md`（写清 DCO `git commit -s` 要求、开发与 PR 流程、MIT 许可证口径）与 `CHANGELOG.md`（按 Keep a Changelog 通用格式，基于当前真实版本线，不编造未发布版本号）。
2. N-n（N13）：新增个人信息合规文档（先查 `server/src` 与 `contract/` 现有真实字段与表结构，如实写清框架默认采集/存储哪些用户个人数据、存储位置、脱敏/审计日志处理现状、账号注销/删除清理口径，并把尚未实现的清理能力如实标注为待实现，不编造）。

规矩：
- 只改文档，不改业务代码，不建库，不碰 #95/#121/#147/#148/#149 路径，不碰 pet_retail 和进销存。
- 开一张 ready PR（职责清楚），不合并，跑快档检查与文档命名词表检查，reviewer 独立审 PASS。
- 不 force push，不用 --no-verify，最长 4 小时。

RESULT.md 首段三四句大白话：完成了哪两项、PR 链接、检查和 reviewer 结论。最后一行输出 `=== RUN COMPLETE ===`。
