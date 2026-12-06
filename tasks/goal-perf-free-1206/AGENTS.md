# 本目录的薄入口（助理写，2026-12-06：只许免费模型）

整个任务只用免费的 swe-2-1-high：读材料、写代码、跑测试、起环境、真点截图都由主会话自己做。
- 不许用任何收费模型：不许切 Fable、Opus、Astra、Sol、Fusion、lightning 或任何 Claude、GPT 型号；不许调 Antigravity（agy，含 Carbon、Neon）；不许用 ChatGPT CLI。需要收费模型的环节一律不做，写进 RESULT.md 的“待申请收费模型”一节（做什么、为什么、建议用哪个模型、估几次）。
- 唯一允许的子代理是本目录 `.devin/agents/reviewer.md`（同样是免费 swe-2-1-high），用来独立审代码和证据；写代码的上下文不能审自己的代码。开工第一步在 `~/agent-work/assistant/models.txt` 核对 swe-2-1-high 标为 Free，不是就停并写明。
- 除 reviewer 外不许派别的子代理，不许再开会话。
- 遇到“rate limit”“quota”或免费模型限速提示：立刻停手，不重试、不换模型，把做到哪写进 RESULT.md，最后一行输出 `=== RUN COMPLETE ===`。
