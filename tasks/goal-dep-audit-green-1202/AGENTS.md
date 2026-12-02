# 本目录的薄入口（助理写，2026-12-02）

主会话是协调和执行：读材料、改代码、跑命令都可以自己做，模型是免费的 swe-2-1-high。
- 出方案、拆步骤、技术选型：交给子代理 `planner`（Fable）。
- 技术核验、代码审查、判断能不能合并：交给子代理 `reviewer`（Opus），它必须是没写过这段代码的会话。
- 页面体验验收（每页从页首到页尾看布局和体验）：交给子代理 `product-check`（Opus），和 reviewer 分开调用。
- 登录、权限、令牌、钱相关的改动，reviewer 通过后再用 Antigravity 命令行交叉审：`~/.local/bin/agy --print="<审查要求和 diff 路径>" --model gemini-4-carbon-high --print-timeout 600s`，Carbon 不可用时换 `gemini-4-neon-high`。
- 除这三个子代理外不许派别的子代理，不许再开会话。不读本目录、所用仓库 checkout 和任务里点名的文件以外的规范或规则。
- 收费子代理只在上面的关口用，不拿来写代码、跑命令、读大量文件。
