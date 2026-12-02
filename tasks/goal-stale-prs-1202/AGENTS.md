# 本目录的薄入口（助理写，2026-12-02 按老板 00:39 定的分工）

主会话用免费的 swe-2-1-high：读材料、普通代码、跑测试、起环境、真点截图都由主会话自己做。
Carbon、Neon 只在 Antigravity 里用命令行调，不用 Devin 里的同名模型：
`~/.local/bin/agy --print="<要求，附文件路径>" --model <型号> --print-timeout 900s`，结果存进工作目录 `agy/` 下的文件。

## 方案（只在大方案、登录权限钱的设计时走；小修小补直接按施工单做）
1. 三家各自独立出一稿，互相看不到：子代理 `planner-fable`（Fable 5.2）一稿；agy `gemini-4-carbon-high` 一稿；子代理 `astra`（Astra 6.2）一稿。
2. Fable 和 Carbon 互审：`planner-fable` 审 Carbon 稿，agy Carbon 审 Fable 稿。
3. 子代理 `astra` 拿两份互审结果对照自己那稿，出对比和最终方案。照最终方案施工。

## 写代码
- 核心功能（登录、会话、权限、令牌、钱、审批、审计、数据隔离、框架内核和运行时）交给子代理 `core-coder`（Opus 5.5）。
- 其余代码主会话自己写。

## 检查
- 代码核验、证据核验、页面体验验收（看点测表和全屏截图，每页从页首到页尾）都用 agy `gemini-4-neon-medium`，必须给它 diff、测试输出、截图的文件路径。
- 你认为 Neon 的检查结果有问题（漏查、误判、自相矛盾、证据对不上）时，交给子代理 `sol-check` 复核，以它的结论为准，并写明分歧。
- 写代码的会话不能检查自己的代码。

## 限制
- 除上面四个子代理外不许派别的子代理，不许再开会话。不读本目录、所用仓库 checkout 和任务里点名的文件以外的规范或规则。
- 收费模型（Fable、Astra、Opus、Sol）只在上面的关口用，不拿来跑命令、读大量文件。
- 开工第一步：在 `~/agent-work/assistant/models.txt` 核对 `.devin/agents/` 里每个 model 都存在。`sol-check` 用 GPT-6.2 Sol（老板截图确认列表里有，Medium Thinking）；文件里写的是 `gpt-6-2-sol-medium`，若 models.txt 里写法不同就改成列表里 GPT-6.2 Sol 的确切名字，不换别的型号。其他型号不存在就停并写明。
